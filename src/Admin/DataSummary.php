<?php
/**
 * Data-summary counts helper.
 *
 * @package Vakanssi\Admin
 */

namespace Vakanssi\Admin;

use Vakanssi\Security\ProtectedStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only counts of how much hiring data a site holds — powers the
 * "Data summary" card on Tools → Data.
 */
final class DataSummary {

	/**
	 * Counts of jobs, applications, candidates, and stored CV files, plus a
	 * human-readable storage size.
	 *
	 * @return array<string,int|string>
	 */
	public function counts() {
		global $wpdb;

		$post_counts   = wp_count_posts( 'vakanssi_job' );
		$counted_stati = array( 'publish', 'draft', 'pending', 'future', 'private', \Vakanssi\Modules\Jobs\SampleJobs::STATUS );
		$jobs          = 0;
		foreach ( $counted_stati as $status ) {
			$jobs += (int) ( isset( $post_counts->$status ) ? $post_counts->$status : 0 );
		}

		$row = static function ( $table_name ) use ( $wpdb ) {
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', vakanssi_table( $table_name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- row count of a custom table for the Data summary card; no WordPress API reads plugin tables, and this result is not cached because it must be fresh for this request.
		};

		return array(
			'jobs'         => $jobs,
			'applications' => $row( 'applications' ),
			'candidates'   => $row( 'candidates' ),
			'files'        => $row( 'files' ),
			'storage'      => size_format( $this->storage_bytes() ),
		);
	}

	/**
	 * Total bytes on disk in the protected CV storage directory, excluding the
	 * storage guard files ({@see ProtectedStorage::GUARD_FILES}) and any
	 * dotfile.
	 *
	 * @return int
	 */
	private function storage_bytes() {
		$storage = new ProtectedStorage();
		$dir     = $storage->base_dir();
		if ( ! $storage->has_valid_location() || ! is_dir( $dir ) ) {
			return 0;
		}

		$bytes    = 0;
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			$name = $file->getFilename();
			if ( '.' === substr( $name, 0, 1 ) || in_array( $name, ProtectedStorage::GUARD_FILES, true ) ) {
				continue;
			}
			$bytes += (int) $file->getSize();
		}

		return $bytes;
	}
}
