<?php
/**
 * Candidate file (CV) repository.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Database\Repositories;

use Vakanssi\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persists CV/attachment metadata. The bytes live in protected storage; this
 * table records the path, original filename, mime, size, and hash.
 */
class FileRepository extends Repository {

	/**
	 * {@inheritDoc}
	 */
	protected function table() {
		return 'files';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function formats() {
		return array(
			'application_id' => '%d',
			'candidate_id'   => '%d',
			'attachment_id'  => '%d',
			'path'           => '%s',
			'filename'       => '%s',
			'mime'           => '%s',
			'size'           => '%d',
			'hash'           => '%s',
			'created_at'     => '%s',
		);
	}

	/**
	 * All file rows for an application.
	 *
	 * @param int $application_id Application id.
	 * @return array<int, array<string, mixed>>
	 */
	public function for_application( $application_id ) {
		global $wpdb;

		$table = $this->full_table();

		return $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_files; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT * FROM %i WHERE application_id = %d ORDER BY id ASC', array( $table, (int) $application_id ) ),
			ARRAY_A
		);
	}

	/**
	 * All file rows for an application, as a locking read. Call it inside a
	 * transaction that already holds the application row
	 * ({@see ApplicationRepository::find_for_update()}): it reads the rows as
	 * committed now, not as an older snapshot, so a file attached just before
	 * the lock was taken is included.
	 *
	 * A failed query (a lock-wait timeout, a deadlock) returns false, never an
	 * empty list: callers delete what this lists, so "could not read" must not
	 * look like "no files".
	 *
	 * @param int $application_id Application id.
	 * @return array<int, array<string, mixed>>|false
	 */
	public function for_application_locked( $application_id ) {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_files; no WordPress API reads or writes plugin tables, and this locking read (FOR UPDATE) is not cached because a cached row would bypass the lock.
			$wpdb->prepare( 'SELECT * FROM %i WHERE application_id = %d ORDER BY id ASC FOR UPDATE', array( $this->full_table(), (int) $application_id ) ),
			ARRAY_A
		);

		return '' === $wpdb->last_error ? (array) $rows : false;
	}

	/**
	 * ALL files for several applications at once, keyed by application id.
	 *
	 * The batched twin of {@see for_application()} — same columns, same order
	 * within each group. Distinct from {@see first_for_applications()}, which
	 * returns only the CV a list-table row links to; the GDPR export has to
	 * disclose every retained attachment.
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

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_files; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				'SELECT * FROM %i WHERE application_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY application_id ASC, id ASC',
				array_merge( array( $this->full_table() ), $ids )
			),
			ARRAY_A
		);

		return $this->group_by_application( (array) $rows );
	}

	/**
	 * First (lowest-id) file for each of several applications, keyed by
	 * application id. Applications with no file are absent from the result.
	 *
	 * Lets a list-table page prime every row's CV link in one query instead of
	 * calling for_application() per rendered row.
	 *
	 * @param array<int> $application_ids Application ids.
	 * @return array<int, array<string, mixed>>
	 */
	public function first_for_applications( array $application_ids ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $application_ids ) ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$table = $this->full_table();

		// Ordered id DESC so the lowest id lands last and wins the overwrite,
		// matching for_application()'s "ORDER BY id ASC, take [0]".
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_files; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT * FROM %i WHERE application_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY id DESC', array_merge( array( $table ), $ids ) ),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['application_id'] ] = $row;
		}

		return $out;
	}

	/**
	 * All files for a candidate (across their applications), newest first.
	 *
	 * @param int $candidate_id Candidate id.
	 * @return array<int, array<string, mixed>>
	 */
	public function for_candidate( $candidate_id ) {
		global $wpdb;

		$table = $this->full_table();

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_files; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT * FROM %i WHERE candidate_id = %d ORDER BY id DESC', array( $table, (int) $candidate_id ) ),
			ARRAY_A
		);

		return $rows;
	}

	/**
	 * The N most recently created file rows (newest id first). Used by Site
	 * Health's file-integrity check, which bounds its scan rather than
	 * reading a potentially huge table on every page load.
	 *
	 * @param int $limit Maximum rows.
	 * @return array<int, array<string, mixed>>
	 */
	public function newest( $limit = 200 ) {
		global $wpdb;

		$table = $this->full_table();

		return $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_files; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT id, path FROM %i ORDER BY id DESC LIMIT %d', array( $table, (int) $limit ) ),
			ARRAY_A
		);
	}

	/**
	 * Every stored file name this site's table records, distinct. Unbounded on
	 * purpose and therefore only for the whole-site deletes (uninstall purge,
	 * site deletion, Remove all applicant data), which delete a previous
	 * storage folder file by file rather than recursively
	 * ({@see \Vakanssi\Security\ProtectedStorage::delete_storage()}). An
	 * absent table yields an empty list, not a database error.
	 *
	 * @return array<int, string>
	 */
	public function all_paths() {
		global $wpdb;

		$suppressed = $wpdb->suppress_errors( true );
		$paths      = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_files; no WordPress API reads plugin tables, and this whole-table read happens once per site-wide delete, so it is not cached.
			$wpdb->prepare( 'SELECT DISTINCT path FROM %i', $this->full_table() )
		);
		$wpdb->suppress_errors( $suppressed );

		return array_values( array_filter( array_map( 'strval', (array) $paths ) ) );
	}

	/**
	 * Stored paths for each of several content hashes, keyed by hash. Hashes
	 * with no row are absent. Callers pass a small batch (the old-file cleanup
	 * sends 25 at a time); `hash` has no index, and one IN query per batch is
	 * enough for a one-off admin action.
	 *
	 * @param array<int, string> $hashes Lowercase sha256 hex digests.
	 * @return array<string, array<int, string>>
	 */
	public function paths_for_hashes( array $hashes ) {
		global $wpdb;

		$valid = array();
		foreach ( $hashes as $hash ) {
			$hash = (string) $hash;
			if ( 1 === preg_match( '/^[0-9a-f]{64}$/', $hash ) ) {
				$valid[ $hash ] = $hash;
			}
		}
		$hashes = array_values( $valid );
		if ( array() === $hashes ) {
			return array();
		}

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_files; no WordPress API reads plugin tables, and the answer must be fresh because files are deleted on the strength of it.
			$wpdb->prepare(
				'SELECT hash, path FROM %i WHERE hash IN (' . implode( ', ', array_fill( 0, count( $hashes ), '%s' ) ) . ')',
				array_merge( array( $this->full_table() ), $hashes )
			),
			ARRAY_A
		);

		$found = array();
		foreach ( (array) $rows as $row ) {
			$found[ (string) $row['hash'] ][] = (string) $row['path'];
		}

		return $found;
	}

	/**
	 * Whether this site's table records at least one candidate file. One
	 * indexed row read, for the storage notice that every Vakanssi screen
	 * renders ({@see \Vakanssi\Admin\StorageNotice::files_at_stake()}). An
	 * absent table reads as no rows, not a database error.
	 *
	 * @return bool
	 */
	public function has_any() {
		global $wpdb;

		$suppressed = $wpdb->suppress_errors( true );
		$found      = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_files; no WordPress API reads plugin tables, and the answer must be fresh on every screen load, so it is not cached.
			$wpdb->prepare( 'SELECT id FROM %i LIMIT 1', $this->full_table() )
		);
		$wpdb->suppress_errors( $suppressed );

		return null !== $found;
	}
}
