<?php
/**
 * Pipeline stats service.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Database\Repositories\ApplicationRepository;
use Vakanssi\Support\JobTitle;
use Vakanssi\Security\AuthorizationPolicy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only counts for the recruiter dashboard: new-application velocity,
 * applications waiting in their job's entry stage, and per-job breakdowns.
 *
 * Entry-stage resolution always goes through {@see StageService::first_stage_id()}
 * (memoized per instance here) so "first stage" is derived in exactly one place.
 */
class PipelineStats {

	/**
	 * @var ApplicationRepository
	 */
	private $applications;

	/**
	 * @var StageService
	 */
	private $stages;

	/**
	 * @var AuthorizationPolicy
	 */
	private $policy;

	/**
	 * Per-instance memo of resolved entry stage ids, keyed by job id.
	 *
	 * @var array<int, int>
	 */
	private $entry_stage_cache = array();

	/**
	 * Per-instance memo of computed aggregates, keyed by method and arguments
	 * (see {@see memo()}).
	 *
	 * @var array<string, mixed>
	 */
	private $memo = array();

	/**
	 * Memoize one aggregate for the lifetime of this instance.
	 *
	 * Hiring HQ asks the same questions more than once while rendering: the
	 * unviewed tile prints `oldest_wait_days( true )` in its subtitle and again
	 * to pick its tone, and `active_total()` is read by the setup checklist
	 * (Admin::site_is_operating()) and again by the command center below it.
	 * Every one of those was a full aggregate over the applications table.
	 *
	 * These are read-only dashboard aggregates: nothing in a render mutates
	 * applications between two reads, and a caller that needs a fresh number
	 * builds its own instance, as Admin::unviewed_count() does.
	 *
	 * @param string   $key     Cache key for the call (method + arguments).
	 * @param callable $compute Producer, run once per distinct key.
	 * @return mixed
	 */
	private function memo( $key, callable $compute ) {
		$full = $key;

		if ( ! array_key_exists( $full, $this->memo ) ) {
			$this->memo[ $full ] = $compute();
		}

		return $this->memo[ $full ];
	}

	/**
	 * Constructor.
	 *
	 * @param ApplicationRepository|null $applications Application repo.
	 * @param StageService|null          $stages       Stage service.
	 * @param AuthorizationPolicy|null   $policy       Authorization policy (collection scoping).
	 */
	public function __construct( ?ApplicationRepository $applications = null, ?StageService $stages = null, ?AuthorizationPolicy $policy = null ) {
		$this->applications = $applications ? $applications : new ApplicationRepository();
		$this->stages       = $stages ? $stages : new StageService();
		$this->policy       = $policy ? $policy : new AuthorizationPolicy();
	}

	/**
	 * Total active applications: the single canonical "in the pipeline" count
	 * every Hiring HQ card reads (COUNT of status = 'active').
	 *
	 * @return int
	 */
	public function active_total() {
		return (int) $this->memo(
			'active_total',
			function () {
				global $wpdb;

				$table = vakanssi_table( 'applications' );

				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i a WHERE a.status = 'active'", $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			}
		);
	}

	/**
	 * Active, not anonymised, applications currently sitting in one stage.
	 *
	 * Anonymised rows are left out so the count covers the same set as
	 * {@see self::oldest_in_stage()} and {@see self::unviewed()}: a queue figure
	 * that is not a plain total.
	 *
	 * @param int $stage_id Stage id.
	 * @return int
	 */
	public function active_in_stage( $stage_id ) {
		global $wpdb;

		$table = vakanssi_table( 'applications' );

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( "SELECT COUNT(*) FROM %i a WHERE a.status = 'active' AND a.anonymized_at IS NULL AND a.stage_id = %d", $table, (int) $stage_id )
		);
	}

	/**
	 * What one stage holds, split into what a queue counts and what it leaves out.
	 *
	 * "Counted" is {@see self::active_in_stage()}. "Left out" is the anonymised
	 * and no longer active applications: the inbox list a queue tile links to
	 * shows every application in the stage, so a tile says how many more that
	 * list holds. One statement, so the tile costs no extra query.
	 *
	 * @param int $stage_id Stage id.
	 * @return array{counted:int, left_out:int}
	 */
	public function stage_split( $stage_id ) {
		global $wpdb;

		$table = vakanssi_table( 'applications' );

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( "SELECT COALESCE( SUM( a.status = 'active' AND a.anonymized_at IS NULL ), 0 ) AS counted, COALESCE( SUM( NOT ( a.status = 'active' AND a.anonymized_at IS NULL ) ), 0 ) AS left_out FROM %i a WHERE a.stage_id = %d", $table, (int) $stage_id ),
			ARRAY_A
		);

		return array(
			'counted'  => (int) ( $row['counted'] ?? 0 ),
			'left_out' => (int) ( $row['left_out'] ?? 0 ),
		);
	}

	/**
	 * Active applications still sitting in their job's entry (first) stage.
	 *
	 * @return int
	 */
	public function needs_review() {
		global $wpdb;

		$table = vakanssi_table( 'applications' );
		$entry = $this->entry_stages();

		if ( empty( $entry ) ) {
			return 0;
		}

		$stage_ids = array_values( array_unique( $entry ) );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				"SELECT a.job_id, a.stage_id, COUNT(*) AS n FROM %i a WHERE a.status = 'active' AND a.anonymized_at IS NULL AND a.stage_id IN (" . implode( ', ', array_fill( 0, count( $stage_ids ), '%d' ) ) . ') GROUP BY a.job_id, a.stage_id',
				array_merge( array( $table ), $stage_ids )
			),
			ARRAY_A
		);

		return $this->in_entry_stage( (array) $rows, $entry );
	}

	/**
	 * Active applications no one has opened yet (no first-view meta row).
	 *
	 * One LEFT JOIN … IS NULL pass; deliberately independent of stages —
	 * "new" here means untouched by a human, not "in the entry stage".
	 *
	 * @return int
	 */
	public function unviewed() {
		global $wpdb;

		$apps = vakanssi_table( 'applications' );
		$meta = vakanssi_table( 'application_meta' );

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications and vakanssi_application_meta; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i a LEFT JOIN %i m ON m.application_id = a.id AND m.meta_key = %s WHERE a.status = 'active' AND a.anonymized_at IS NULL AND m.application_id IS NULL",
				$apps,
				$meta,
				ViewTracker::META_KEY
			)
		);
	}

	/**
	 * Active application counts grouped by job (most applications first).
	 *
	 * @return array<int, array{job_id:int, job_title:string, count:int}>
	 */
	public function per_job() {
		return array_map(
			static function ( $row ) {
				return array(
					'job_id'    => (int) $row['job_id'],
					'job_title' => (string) $row['job_title'],
					'count'     => (int) $row['count'],
				);
			},
			$this->per_job_rows()
		);
	}

	/**
	 * The rows behind {@see per_job()}.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function per_job_rows() {
		global $wpdb;

		$table = vakanssi_table( 'applications' );

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( "SELECT a.job_id, a.job_title, COUNT(*) AS count FROM %i a WHERE a.status = 'active' GROUP BY a.job_id, a.job_title ORDER BY count DESC, a.job_title ASC", $table ),
			ARRAY_A
		);
	}

	/**
	 * Application counts per default-pipeline stage (the funnel snapshot).
	 *
	 * Counts every application by its current stage, mapped onto the default
	 * template stages (name/type/colour) in pipeline order. Terminal stages
	 * (Hired/Rejected) therefore show their totals; open stages show live load.
	 *
	 * `active` is the part of `count` whose status is active: the bottleneck
	 * flag ("Most waiting") is chosen from it, so withdrawn or closed
	 * applications left in an open stage cannot make it the bottleneck.
	 *
	 * @return array<int, array{stage_id:int, name:string, type:string, color:string, count:int, active:int}>
	 */
	public function stage_distribution() {
		$counts = array();
		$active = array();
		foreach ( $this->stage_count_rows() as $row ) {
			$counts[ (int) $row['stage_id'] ] = (int) $row['c'];
			$active[ (int) $row['stage_id'] ] = isset( $row['active'] ) ? (int) $row['active'] : 0;
		}

		$out = array();
		foreach ( $this->stages->for_job( 0 ) as $stage ) {
			$sid   = (int) $stage['id'];
			$out[] = array(
				'stage_id' => $sid,
				'name'     => (string) $stage['name'],
				'type'     => (string) $stage['type'],
				'color'    => (string) $stage['color'],
				'count'    => isset( $counts[ $sid ] ) ? $counts[ $sid ] : 0,
				'active'   => isset( $active[ $sid ] ) ? $active[ $sid ] : 0,
			);
		}

		return $out;
	}

	/**
	 * The rows behind {@see stage_distribution()}: every application counted
	 * by its current stage (`c`), and the active ones among them (`active`).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function stage_count_rows() {
		global $wpdb;

		$table = vakanssi_table( 'applications' );

		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT a.stage_id, COUNT(*) AS c, SUM( CASE WHEN a.status = 'active' THEN 1 ELSE 0 END ) AS active FROM %i a GROUP BY a.stage_id", $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
	}

	/**
	 * Per-job snapshot: active count + unviewed count + age (days) of the oldest
	 * active application, most applications first.
	 *
	 * @return array<int, array{job_id:int, job_title:string, count:int, unviewed:int, oldest_days:int}>
	 */
	public function per_job_detail() {
		$now = time();

		$rows = array_map(
			static function ( $row ) use ( $now ) {
				$oldest_ts = strtotime( (string) $row['oldest'] . ' UTC' );

				return array(
					'job_id'      => (int) $row['job_id'],
					'job_title'   => (string) $row['job_title'],
					'count'       => (int) $row['count'],
					'unviewed'    => (int) $row['unviewed'],
					'oldest_days' => $oldest_ts ? max( 0, (int) floor( ( $now - $oldest_ts ) / DAY_IN_SECONDS ) ) : 0,
				);
			},
			$this->per_job_detail_rows()
		);

		// A job applied to while untitled and named since has an
		// empty-snapshot row and a named one; they are one job.
		$rows = JobTitle::fold_untitled_rows( $rows, array( 'count', 'unviewed' ), array( 'oldest_days' ) );
		$rows = JobTitle::by_count_then_position( $rows, 'count' );

		return $rows;
	}

	/**
	 * The rows behind {@see per_job_detail()}.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function per_job_detail_rows() {
		global $wpdb;

		$apps = vakanssi_table( 'applications' );
		$meta = vakanssi_table( 'application_meta' );

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications and vakanssi_application_meta; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				"SELECT a.job_id, a.job_title, COUNT(*) AS count, MIN( CASE WHEN a.anonymized_at IS NULL THEN a.created_at END ) AS oldest, SUM( CASE WHEN a.anonymized_at IS NULL AND NOT EXISTS( SELECT 1 FROM %i m WHERE m.application_id = a.id AND m.meta_key = %s ) THEN 1 ELSE 0 END ) AS unviewed FROM %i a WHERE a.status = 'active' GROUP BY a.job_id, a.job_title ORDER BY count DESC, a.job_title ASC",
				$meta,
				ViewTracker::META_KEY,
				$apps
			),
			ARRAY_A
		);
	}

	/**
	 * Count active applications still in their job's entry stage that have been
	 * waiting longer than a threshold (pragmatic "aging" — time since applied,
	 * not true per-stage SLA).
	 *
	 * @param int $days Age threshold in days.
	 * @return int
	 */
	public function stuck_count( $days = 7 ) {
		global $wpdb;

		$table  = vakanssi_table( 'applications' );
		$entry  = $this->entry_stages();
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( '-' . max( 0, (int) $days ) . ' days' ) );

		if ( empty( $entry ) ) {
			return 0;
		}

		$stage_ids = array_values( array_unique( $entry ) );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				"SELECT a.job_id, a.stage_id, COUNT(*) AS n FROM %i a WHERE a.status = 'active' AND a.anonymized_at IS NULL AND a.stage_id IN (" . implode( ', ', array_fill( 0, count( $stage_ids ), '%d' ) ) . ') AND a.created_at <= %s GROUP BY a.job_id, a.stage_id',
				array_merge( array( $table ), $stage_ids, array( $cutoff ) )
			),
			ARRAY_A
		);

		return $this->in_entry_stage( (array) $rows, $entry );
	}

	/**
	 * Age in whole days of the longest-waiting active application, or null when
	 * there are none.
	 *
	 * Aging is the most actionable number Hiring HQ can show: "42 unviewed" is a
	 * workload, "42 unviewed, the oldest waiting 18 days" is a problem. Measured
	 * from `created_at`, which is when the candidate started waiting on us.
	 *
	 * @param bool $unviewed_only Restrict to applications nobody has opened.
	 * @return int|null
	 */
	public function oldest_wait_days( $unviewed_only = false ) {
		$unviewed_only = (bool) $unviewed_only;

		return $this->memo(
			'oldest_wait_days:' . ( $unviewed_only ? '1' : '0' ),
			function () use ( $unviewed_only ) {
				global $wpdb;

				$apps = vakanssi_table( 'applications' );
				$meta = vakanssi_table( 'application_meta' );

				if ( $unviewed_only ) {
					$oldest = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications and vakanssi_application_meta; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
						$wpdb->prepare(
							"SELECT MIN(a.created_at) FROM %i a LEFT JOIN %i m ON m.application_id = a.id AND m.meta_key = %s WHERE a.status = 'active' AND a.anonymized_at IS NULL AND m.application_id IS NULL",
							$apps,
							$meta,
							ViewTracker::META_KEY
						)
					);
				} else {
					$oldest = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(a.created_at) FROM %i a WHERE a.status = 'active' AND a.anonymized_at IS NULL", $apps ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				}

				return $this->days_since( $oldest );
			}
		);
	}

	/**
	 * Age in whole days of the longest-waiting active application in one stage.
	 *
	 * @param int $stage_id Stage id.
	 * @return int|null
	 */
	public function oldest_in_stage( $stage_id ) {
		global $wpdb;

		$stage_id = (int) $stage_id;
		if ( $stage_id <= 0 ) {
			return null;
		}

		$apps = vakanssi_table( 'applications' );

		$oldest = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(a.created_at) FROM %i a WHERE a.status = 'active' AND a.anonymized_at IS NULL AND a.stage_id = %d", $apps, $stage_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.

		return $this->days_since( $oldest );
	}

	/**
	 * Published jobs that have never received an application, with how long
	 * each has been published. Published is not open: Hiring HQ keeps only the
	 * roles still taking applications through their own form
	 * ({@see \Vakanssi\Admin\RecruiterDashboard}).
	 *
	 * A live role nobody has applied to is a distribution problem, and the plugin
	 * knows about it well before the person who posted it does.
	 *
	 * One LEFT JOIN, not one `COUNT(*)` per role. The loop this replaces was
	 * wrong twice over: it ran up to fifty queries to fill one tile subtitle,
	 * and `posts_per_page => 50` under `get_posts()`'s default date-DESC order
	 * took the fifty NEWEST roles and then threw away exactly those with the
	 * `$min_days` filter. On a site with more than fifty published roles it
	 * could therefore answer "none" no matter how many quiet roles there were,
	 * which is the one kind of site the tile exists for. There is no row cap
	 * here on purpose: a ceiling on a "how many" query is a ceiling on the
	 * answer, and the result is already bounded by the published roles nobody
	 * has applied to. Joining `$wpdb->posts` follows PolylangJobFields.
	 *
	 * This count stays UNSCOPED, unlike every aggregate above it. "Does this
	 * role have any applicant at all" is a fact about the job posting, not about
	 * the applications a given viewer may read, and the tile it feeds counts
	 * every open role whoever is reading. Scoping only this half
	 * would leave the two halves of one sentence disagreeing: "12 open roles, 9
	 * with no applicants yet", where the nine were only the roles whose
	 * applicants this reader is walled off from.
	 *
	 * @param int $min_days Only report roles published at least this long ago.
	 * @return array<int, array{job_id:int, job_title:string, days:int}>
	 */
	public function jobs_without_applications( $min_days = 14 ) {
		global $wpdb;

		$apps   = vakanssi_table( 'applications' );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 0, (int) $min_days ) * DAY_IN_SECONDS );

		// Every table identifier, including the core $wpdb->posts property, is
		// bound via %i, so no SQL string in the plugin interpolates a table
		// identifier, not even a core one.
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- joins wp_posts to custom table vakanssi_applications, an anti-join WP_Query cannot express; not cached because it must be fresh for this request.
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_date_gmt
				FROM %i p
				LEFT JOIN %i a ON a.job_id = p.ID
				WHERE p.post_type = %s AND p.post_status = 'publish' AND p.post_date_gmt <= %s
				GROUP BY p.ID, p.post_title, p.post_date_gmt
				HAVING COUNT(a.id) = 0
				ORDER BY p.post_date_gmt ASC",
				$wpdb->posts,
				$apps,
				'vakanssi_job',
				$cutoff
			),
			ARRAY_A
		);

		$out = array();
		foreach ( $rows as $row ) {
			$days = $this->days_since( (string) $row['post_date_gmt'] );
			if ( null === $days ) {
				// A publish date SQL will compare but PHP cannot read (a legacy
				// zero date). It was skipped before this change too.
				continue;
			}

			$out[] = array(
				'job_id'    => (int) $row['ID'],
				'job_title' => (string) $row['post_title'],
				'days'      => $days,
			);
		}

		return $out;
	}

	/**
	 * Whole days between a UTC datetime and now, or null when there is no date.
	 *
	 * @param string|null $datetime UTC `Y-m-d H:i:s`.
	 * @return int|null
	 */
	private function days_since( $datetime ) {
		$datetime = (string) $datetime;
		if ( '' === $datetime ) {
			return null;
		}

		$then = strtotime( $datetime . ' UTC' );
		if ( ! $then ) {
			return null;
		}

		return max( 0, (int) floor( ( time() - $then ) / DAY_IN_SECONDS ) );
	}

	/**
	 * Distinct job ids with active applications (drives which entry stages
	 * needs_review/stuck_count resolve).
	 *
	 * @return int[]
	 */
	private function active_job_ids() {
		return (array) $this->memo(
			'active_job_ids',
			function () {
				global $wpdb;

				$table = vakanssi_table( 'applications' );

				return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT a.job_id FROM %i a WHERE a.status = 'active'", $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			}
		);
	}

	/**
	 * Every job with active applications, mapped to its entry stage, for
	 * needs_review() and stuck_count(). Jobs whose
	 * entry stage cannot be resolved are left out, as they always were.
	 *
	 * @return array<int, int> Job id => entry stage id.
	 */
	private function entry_stages() {
		$job_ids = $this->active_job_ids();

		// Resolve every job's pipeline in one query rather than one (before the
		// template fallback was cached, two) per job.
		$this->stages->prime_jobs( $job_ids );

		$entry = array();
		foreach ( $job_ids as $job_id ) {
			$stage_id = $this->entry_stage_id( (int) $job_id );
			if ( $stage_id > 0 ) {
				$entry[ (int) $job_id ] = $stage_id;
			}
		}

		return $entry;
	}

	/**
	 * Sum the per-(job, stage) counts that sit in their job's entry stage.
	 *
	 * The statement selects by stage alone (`stage_id IN (...)`, so it
	 * keeps using the stage index) and groups by job and stage; a job's rows
	 * count only in that job's own entry stage.
	 *
	 * @param array<int, array<string, mixed>> $rows  Rows of job_id, stage_id, n.
	 * @param array<int, int>                  $entry Job id => entry stage id.
	 * @return int
	 */
	private function in_entry_stage( array $rows, array $entry ) {
		$total = 0;
		foreach ( $rows as $row ) {
			$job_id = (int) $row['job_id'];
			if ( isset( $entry[ $job_id ] ) && (int) $row['stage_id'] === $entry[ $job_id ] ) {
				$total += (int) $row['n'];
			}
		}

		return $total;
	}

	/**
	 * Resolve and memoize a job's entry stage id.
	 *
	 * @param int $job_id Job id.
	 * @return int
	 */
	private function entry_stage_id( $job_id ) {
		$job_id = (int) $job_id;

		if ( ! isset( $this->entry_stage_cache[ $job_id ] ) ) {
			$this->entry_stage_cache[ $job_id ] = $this->stages->first_stage_id( $job_id );
		}

		return $this->entry_stage_cache[ $job_id ];
	}
}
