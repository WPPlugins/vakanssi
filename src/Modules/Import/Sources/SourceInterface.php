<?php
/**
 * Import-source contract.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Sources;

use Vakanssi\Modules\Import\ImportLog;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Contract every competitor-import source implements.
 *
 * A source knows how ONE other plugin stores its jobs and applications (its
 * post types, meta keys, and statuses) and how to translate a single record
 * into Vakanssi's data model. It never modifies or deletes source data.
 *
 * Orchestration — batching, cursors, idempotency bookkeeping, and progress —
 * lives in {@see \Vakanssi\Modules\Import\ImportRunner}, so sources stay pure
 * per-record mappers. Detection works off raw `wp_posts` rows, so a source can
 * be imported even when its plugin has already been deactivated.
 */
interface SourceInterface {

	/**
	 * Stable, unique source key (lowercase, hyphenated). Used in option keys and
	 * import-source references, so it must not change once shipped.
	 *
	 * @return string
	 */
	public function key();

	/**
	 * Human-readable, translated label (usually the source plugin's name).
	 *
	 * @return string
	 */
	public function label();

	/**
	 * The source plugin's job post type.
	 *
	 * @return string
	 */
	public function jobs_post_type();

	/**
	 * The source plugin's application post type.
	 *
	 * @return string
	 */
	public function applications_post_type();

	/**
	 * Import a single source job post into a new `vakanssi_job` post.
	 *
	 * Reads only; never mutates the source post. Detailed mapping notes
	 * (unmapped terms, unparsable meta) are appended to the log.
	 *
	 * @param \WP_Post  $post Source job post.
	 * @param ImportLog $log  Import log.
	 * @return int New Vakanssi job id, or 0 on failure.
	 */
	public function import_job( \WP_Post $post, ImportLog $log );

	/**
	 * Import a single source application post against an already-imported job.
	 *
	 * Creates/deduplicates the candidate, creates the application in the mapped
	 * pipeline stage, and copies (never moves) any resume file into protected
	 * storage.
	 *
	 * @param \WP_Post  $post          Source application post.
	 * @param int       $target_job_id The imported Vakanssi job id.
	 * @param ImportLog $log           Import log.
	 * @return int New application id, or 0 on failure.
	 */
	public function import_application( \WP_Post $post, $target_job_id, ImportLog $log );
}
