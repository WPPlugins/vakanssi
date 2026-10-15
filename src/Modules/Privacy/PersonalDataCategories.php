<?php
/**
 * The single declaration of what counts as a candidate's personal data.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Privacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One list, consumed by the data-lifecycle paths.
 *
 * The export and erase sides used to keep their own hand-maintained lists of
 * "tables that hold the subject's personal data" — one in
 * {@see \Vakanssi\Modules\Pipeline\ApplicationService}, one in
 * {@see RetentionService}, and nothing at all in {@see PrivacyExporter}. They
 * drifted, exactly as duplicated lists do: the eraser destroyed recruiter notes,
 * interview notes and the sent-email log, while a
 * subject-access request returned none of them. A data subject could therefore
 * be told less than was held about them, and then have it deleted.
 *
 * Adding an `application` category here puts its table into the erasure and
 * anonymisation cascades at once, and names the export group its section of
 * the export carries. `tests/Integration/PersonalDataParityTest.php` reads
 * this list and fails if any candidate-/application-linked table is added
 * without being classified either as a category or as
 * {@see HANDLED_ELSEWHERE}.
 */
final class PersonalDataCategories {

	/**
	 * Every category of the subject's personal data that lives in its own table.
	 *
	 * - `table`        — logical table name (resolve with `vakanssi_table()`).
	 * - `scope`        — which id the rows hang off, i.e. which cleanup owns
	 *                    them: `application` for the application cascade.
	 * - `export_group` — the WP personal-data export group the exporter emits
	 *                    for the category, when it has a section there.
	 *
	 * @var array<string, array{table: string, scope: string, export_group?: string}>
	 */
	const CATEGORIES = array(
		'notes'          => array(
			'table'        => 'notes',
			'scope'        => 'application',
			'export_group' => 'vakanssi_notes',
		),
		// A table not every site has; the cascades skip it where it is absent.
		'evaluations'    => array(
			'table'        => 'evaluations',
			'scope'        => 'application',
		),
		'emails'         => array(
			'table'        => 'emails',
			'scope'        => 'application',
			'export_group' => 'vakanssi_emails',
		),
		'interviews'     => array(
			'table'        => 'interviews',
			'scope'        => 'application',
			'export_group' => 'vakanssi_interviews',
		),
	);

	/**
	 * Candidate-/application-linked tables that are deliberately NOT categories,
	 * with the reason each is handled somewhere else. The parity test requires
	 * every such table to appear here, so a newly added one cannot quietly skip
	 * classification.
	 *
	 * - `candidates` / `applications` — the subject's core records; exported and
	 *   erased directly by {@see PrivacyExporter} / {@see PrivacyEraser} rather
	 *   than through the generic cascade.
	 * - `application_meta`            — per-application values such as the cover
	 *   letter; exported inline on the application and deleted by
	 *   {@see \Vakanssi\Modules\Pipeline\ApplicationService::delete()}, which also
	 *   owns the CV bytes it is paired with.
	 * - `files`                       — CV metadata; exported inline on the
	 *   application, and deleted alongside the physical bytes (a filesystem
	 *   operation the generic row cascade must not attempt).
	 * - `stage_events`                — pipeline timestamps, no personal data of
	 *   the subject; purged by StageEventLogger on application delete and by
	 *   {@see \Vakanssi\Modules\Jobs\JobDataReaper} when a job is deleted.
	 * - `activity`                    — the audit trail, deliberately RETAINED for
	 *   accountability; stores entity ids and an anonymised IP, never candidate PII.
	 *
	 * @var string[]
	 */
	const HANDLED_ELSEWHERE = array(
		'candidates',
		'applications',
		'application_meta',
		'files',
		'stage_events',
		'activity',
	);

	/**
	 * All declared categories.
	 *
	 * @return array<string, array{table: string, scope: string, export_group: string}>
	 */
	public static function all() {
		return self::CATEGORIES;
	}

	/**
	 * Logical table names for a scope.
	 *
	 * @param string $scope A category's `scope` value.
	 * @return string[]
	 */
	public static function tables_for( $scope ) {
		$tables = array();
		foreach ( self::CATEGORIES as $definition ) {
			if ( $scope === $definition['scope'] ) {
				$tables[] = $definition['table'];
			}
		}

		return $tables;
	}

	/**
	 * Tables cascaded when an application is deleted or anonymised.
	 *
	 * @return string[]
	 */
	public static function application_tables() {
		return self::tables_for( 'application' );
	}
}
