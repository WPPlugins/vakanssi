<?php
/**
 * Check and import of a candidates CSV from another applicant tracking system.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Ats;

use Vakanssi\Database\Repositories\ApplicationMetaRepository;
use Vakanssi\Database\Repositories\ApplicationRepository;
use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Database\Repositories\NoteRepository;
use Vakanssi\Modules\Import\ImportLock;
use Vakanssi\Modules\Import\ImportLog;
use Vakanssi\Modules\Import\Sources\AbstractSource;
use Vakanssi\Modules\Intake\CaptureService;
use Vakanssi\Modules\Pipeline\StageService;
use Vakanssi\Modules\Pipeline\ViewTracker;
use Vakanssi\Support\EmailIdentity;
use Vakanssi\Support\Transaction;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The two passes over a stored upload ({@see AtsStore}).
 *
 * **Check** ({@see check()}) reads the whole file in 500-row chunks and
 * writes nothing but the report: how many people are new or already here
 * (one lookup per chunk), how many applications would be added or skipped,
 * every job title with its match, every stage value with a guessed stage,
 * how many applications are past the retention period.
 *
 * **Import** ({@see run()}) walks the file again from a byte cursor in
 * batches of 25 (`vakanssi/ats_import/batch_size`), each batch in one
 * database transaction together with the cursor and the row-key map, so a
 * batch either lands whole or not at all and a re-run resumes after the last
 * one that landed. A batch that fails is tried again row by row, so one row
 * the database refuses is reported and left out instead of stopping the
 * import ({@see run_batch()}). Each import request holds the importing
 * user's lock ({@see AtsState::lock()}) for its whole run, and its batches
 * also hold ImportLock('ats'), so batches run one at a time across the site
 * (they share candidates and jobs) while one admin's import never blocks
 * another admin's upload or check.
 *
 * Per row: the person by normalised email ({@see CandidateRepository::upsert_by_identity()},
 * a differing name or phone kept as the apply form keeps it), the job by
 * title or a new draft closed to applications ({@see AtsJobs}), an
 * application in the chosen stage (a disqualified row in the lost stage),
 * dated from the file with retention counted from that date or from the
 * import (the operator's choice), marked as already viewed, and one staff
 * note with the free-text columns. A row whose key ({@see row_key()}) was
 * imported before, or whose person already has an application to that job,
 * is skipped and reported. Nothing is mailed: this writes the rows directly,
 * as the other importers do, so no `vakanssi/application/created` fires.
 */
final class AtsImporter {

	/**
	 * Import lock and log key, and the key `vakanssi/import/completed` gets.
	 */
	const KEY = 'ats';

	/**
	 * Row-key map shard option, without the `vakanssi_` prefix; two hex
	 * characters of the key are appended (at most 256 shards).
	 */
	const MAP_PREFIX = 'import_map_ats_';

	/**
	 * Default rows per import batch.
	 */
	const BATCH_SIZE = 25;

	/**
	 * Default most data rows a file may have.
	 */
	const MAX_ROWS = 100000;

	/**
	 * Rows per database lookup during the check.
	 */
	const CHUNK = 500;

	/**
	 * Most distinct stage values; more means the wrong column was mapped.
	 */
	const MAX_STAGE_VALUES = 100;

	/**
	 * Most distinct job titles; more means the wrong column was mapped.
	 */
	const MAX_JOB_TITLES = 2000;

	/**
	 * The import's running totals.
	 */
	const TOTALS = array( 'applications', 'candidates_created', 'candidate_only', 'already_imported', 'duplicates', 'invalid', 'no_job', 'vetoed', 'not_saved', 'problems', 'jobs_created' );

	/**
	 * Candidates.
	 *
	 * @var CandidateRepository
	 */
	private $candidates;

	/**
	 * Applications.
	 *
	 * @var ApplicationRepository
	 */
	private $applications;

	/**
	 * Stages.
	 *
	 * @var StageService
	 */
	private $stages;

	/**
	 * Jobs.
	 *
	 * @var AtsJobs
	 */
	private $jobs;

	/**
	 * Storage.
	 *
	 * @var AtsStore
	 */
	private $store;

	/**
	 * The user whose lock {@see run()} holds, 0 for none.
	 *
	 * @var int
	 */
	private $held_user = 0;

	/**
	 * Whether {@see run()} holds the site-wide batch lock.
	 *
	 * @var bool
	 */
	private $held_batch = false;

	/**
	 * The transaction of the batch being written, if any.
	 *
	 * @var Transaction|null
	 */
	private $batch_tx = null;

	/**
	 * Whether this instance registered its shutdown function.
	 *
	 * @var bool
	 */
	private $on_shutdown = false;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->candidates   = new CandidateRepository();
		$this->applications = new ApplicationRepository();
		$this->stages       = new StageService();
		$this->jobs         = new AtsJobs();
		$this->store        = new AtsStore();
	}

	/**
	 * Rows per import batch.
	 *
	 * @return int
	 */
	public static function batch_size() {
		/**
		 * Filters how many rows of an ATS candidate import go in one batch
		 * (one database transaction).
		 *
		 * @param int $rows Default 25.
		 */
		return max( 1, (int) apply_filters( 'vakanssi/ats_import/batch_size', self::BATCH_SIZE ) );
	}

	/**
	 * Most data rows a file may have.
	 *
	 * @return int
	 */
	public static function max_rows() {
		/**
		 * Filters the most data rows an ATS candidates CSV may have.
		 *
		 * @param int $rows Default 100,000.
		 */
		return max( 1, (int) apply_filters( 'vakanssi/ats_import/max_rows', self::MAX_ROWS ) );
	}

	/**
	 * Whether a row with no job becomes a candidate without an application.
	 *
	 * Candidates are listed by application here, so a person with none
	 * could never be found: such a row is skipped and counted, unless a
	 * screen that lists people without an application runs.
	 *
	 * @return bool
	 */
	public static function keeps_jobless_rows() {
		$allowed = false;
		return $allowed;
	}

	/**
	 * Why a row with no job is skipped, as a clause for a sentence.
	 *
	 * @return string
	 */
	public static function jobless_skip_reason() {
		$reason = __( 'the free plan lists candidates by application', 'vakanssi' );
		return $reason;
	}

	/**
	 * Whether a row's tags go into the candidate tag store.
	 *
	 * @return bool
	 */
	public static function imports_tags() {
		$on = false;
		return $on;
	}

	/**
	 * The row-key map key of a row: what makes it "already imported".
	 *
	 * Its id in the other system together with its job (the job's id there,
	 * else its folded title), because one id may stand for a person with an
	 * application to each of several jobs. A row with no id is keyed by its
	 * folded name, address, phone digits, job and date cell as written, so
	 * the same file uploaded again is skipped row for row.
	 *
	 * @param string               $preset Preset key.
	 * @param array<string, mixed> $data   Normalised row.
	 * @return string 32 hex characters.
	 */
	public static function row_key( $preset, array $data ) {
		$job = '' !== (string) $data['job_external_id'] ? 'job-id:' . $data['job_external_id'] : 'job:' . AtsJobs::fold( (string) $data['job_title'] );
		if ( '' !== (string) $data['external_id'] ) {
			return md5( implode( "\n", array( (string) $preset, 'id:' . $data['external_id'], $job ) ) );
		}
		$email = '' !== (string) $data['email'] ? (string) $data['email'] : (string) $data['email_refused'];

		return md5(
			implode(
				"\n",
				array(
					(string) $preset,
					'row',
					AtsJobs::fold( $data['first_name'] . ' ' . $data['last_name'] ),
					function_exists( 'mb_strtolower' ) ? mb_strtolower( $email, 'UTF-8' ) : strtolower( $email ),
					(string) preg_replace( '/\D+/', '', (string) $data['phone'] ),
					$job,
					AtsJobs::fold( (string) $data['applied_raw'] ),
				)
			)
		);
	}

	/**
	 * The shard option a map key lives in.
	 *
	 * @param string $key Map key.
	 * @return string
	 */
	public static function shard_option( $key ) {
		return self::MAP_PREFIX . substr( (string) $key, 0, 2 );
	}

	/*
	---------------------------------------------------------------------
	 * Check
	 * ------------------------------------------------------------------- */

	/**
	 * The dry run over the whole file. Writes the report, nothing else.
	 *
	 * Always into a new report file, never over the one the state names: the
	 * caller swaps the two once the checked state is saved, so a check that
	 * fails or is not saved leaves the stored state and its report as they
	 * were. The caller names the new file, so it can delete it on any way
	 * out (an error, an exception, a fatal error).
	 *
	 * @param array<string, mixed> $state       Uploaded state with its `map`.
	 * @param string               $report_name New report name ({@see AtsStore::new_name()}), '' to pick one.
	 * @return array<string, mixed>|string The state with `check` and phase `checked`, or an error code.
	 */
	public function check( array $state, $report_name = '' ) {
		$path = $this->store->path( isset( $state['file'] ) ? $state['file'] : '' );
		if ( false === $path ) {
			return 'expired';
		}
		$report_name = '' !== (string) $report_name ? (string) $report_name : AtsStore::new_name( true );
		$report_path = $this->store->new_path( $report_name );
		if ( false === $report_path || ! AtsReport::start( $report_path ) ) {
			$this->store->delete( $report_name );
			return 'storage';
		}

		$headers = (array) $state['headers'];
		$map     = (array) $state['map'];
		$preset  = (string) $state['preset'];
		$utc     = new \DateTimeZone( 'UTC' );
		$site    = wp_timezone();
		$date_at = array_search( 'applied_at', $map, true );
		$months  = AbstractSource::import_retention_months();
		$cutoff  = gmdate( 'Y-m-d H:i:s', (int) strtotime( "-{$months} months", time() ) );
		$jobless = self::keeps_jobless_rows();

		$ctx = array(
			'counts'    => array_fill_keys( array( 'rows', 'applications', 'new_candidates', 'matched_candidates', 'already_imported', 'duplicates', 'invalid', 'no_job', 'candidate_only', 'candidate_only_new', 'not_saved', 'problems', 'disqualified', 'retention_utc', 'retention_site', 'tagged' ), 0 ),
			'known'     => array(),
			'has_app'   => array(),
			'loaded'    => array(),
			'shards'    => array(),
			'seen_keys' => array(),
			'seen_pair' => array(),
			'persons'   => array(),
			'jobless'   => array(),
			'applies'   => array(),
			'jobs'      => array(),
			'stages'    => array(),
			'error'     => '',
		);

		$reader = new AtsReader( $path, (string) $state['delimiter'], (int) $state['data_offset'], (int) $state['data_line'], count( $headers ) );
		$chunk  = array();
		$max    = self::max_rows();
		// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- streamed read.
		while ( null !== ( $row = $reader->next() ) ) {
			if ( ++$ctx['counts']['rows'] > $max ) {
				$ctx['error'] = 'too_many_rows';
				break;
			}
			$chunk[] = $row;
			if ( count( $chunk ) >= self::CHUNK ) {
				$this->check_chunk( $chunk, $ctx, $headers, $map, $preset, $utc, $site, $date_at, $cutoff, $jobless, $report_path );
				$chunk = array();
			}
			if ( '' !== $ctx['error'] ) {
				break;
			}
		}
		$reader->close();
		if ( '' === $ctx['error'] && array() !== $chunk ) {
			$this->check_chunk( $chunk, $ctx, $headers, $map, $preset, $utc, $site, $date_at, $cutoff, $jobless, $report_path );
		}

		$counts                       = $ctx['counts'];
		$counts['rows']               = min( $counts['rows'], $max );
		$counts['new_candidates']    += count( array_keys( $ctx['persons'], 'new', true ) );
		$counts['matched_candidates'] = count( array_keys( $ctx['persons'], 'matched', true ) );
		// People that only rows with no job bring: new unless another row
		// applies for them or they are already here.
		foreach ( array_keys( $ctx['jobless'] ) as $identity ) {
			if ( ! isset( $ctx['applies'][ $identity ] ) && isset( $ctx['persons'][ $identity ] ) && 'new' === $ctx['persons'][ $identity ] ) {
				++$counts['candidate_only_new'];
			}
		}

		$template = $this->stages->for_job( 0 );
		$stages   = array();
		foreach ( $ctx['stages'] as $stage ) {
			$stages[] = array(
				'value' => $stage['value'],
				'rows'  => $stage['rows'],
				'guess' => AtsStages::guess( $stage['value'], $template ),
			);
		}

		$state['report'] = $report_name;
		$state['check']  = $counts + array(
			'jobs'       => array_values( $ctx['jobs'] ),
			'stages'     => $stages,
			'error'      => $ctx['error'],
			'checked_at' => time(),
		);
		$state['phase']  = 'checked';
		unset( $state['cursor'], $state['totals'], $state['stage_map'] );

		return $state;
	}

	/**
	 * Classify one chunk of rows for the check.
	 *
	 * @param array<int, array{line: int, cells: string[]}> $chunk       Rows.
	 * @param array<string, mixed>                          $ctx         Running context (by reference).
	 * @param string[]                                      $headers     Headers.
	 * @param array<int, string>                            $map         Column map.
	 * @param string                                        $preset      Preset.
	 * @param \DateTimeZone                                 $utc         UTC.
	 * @param \DateTimeZone                                 $site        Site zone.
	 * @param int|false                                     $date_at     Date column, or false.
	 * @param string                                        $cutoff      Retention cutoff (UTC).
	 * @param bool                                          $jobless     Whether rows with no job are kept.
	 * @param string                                        $report_path Report path.
	 * @return void
	 */
	private function check_chunk( array $chunk, array &$ctx, array $headers, array $map, $preset, \DateTimeZone $utc, \DateTimeZone $site, $date_at, $cutoff, $jobless, $report_path ) {
		$rows       = array();
		$identities = array();
		foreach ( $chunk as $row ) {
			$n        = AtsColumnMap::normalise( $row['cells'], $map, $headers, $preset, $utc );
			$identity = '' !== $n['data']['email'] ? EmailIdentity::normalize( $n['data']['email'] ) : '';
			$rows[]   = array( $row, $n, $identity );
			if ( '' !== $identity && ! isset( $ctx['known'][ $identity ] ) ) {
				$identities[ $identity ] = true;
			}
		}
		$this->load_people( array_keys( $identities ), $ctx );

		$report = array();
		foreach ( $rows as $item ) {
			list( $row, $n, $identity ) = $item;
			$data                       = $n['data'];
			$warnings                   = array_diff( $n['problems'], array( 'no_identity', 'too_long_for_column' ) );
			$name                       = self::display_name( $data );
			if ( array() !== $n['problems'] ) {
				++$ctx['counts']['problems'];
			}

			if ( in_array( 'no_identity', $n['problems'], true ) ) {
				++$ctx['counts']['invalid'];
				$report[] = array( $row['line'], __( 'Will be skipped', 'vakanssi' ), AtsColumnMap::problem_message( 'no_identity' ), $name );
				continue;
			}

			$key = self::row_key( $preset, $data );
			if ( isset( $ctx['seen_keys'][ $key ] ) || $this->in_map( $key, $ctx['shards'] ) ) {
				++$ctx['counts']['already_imported'];
				$report[] = array( $row['line'], __( 'Will be skipped', 'vakanssi' ), self::skip_message( 'already_imported' ), $name );
				continue;
			}

			if ( in_array( 'too_long_for_column', $n['problems'], true ) ) {
				++$ctx['counts']['not_saved'];
				$report[] = array( $row['line'], __( 'Will not be saved', 'vakanssi' ), AtsColumnMap::problem_message( 'too_long_for_column' ), $name );
				continue;
			}
			$ctx['seen_keys'][ $key ] = true;
			if ( array() !== $data['tags'] ) {
				++$ctx['counts']['tagged'];
			}

			if ( '' === $data['job_title'] ) {
				if ( ! $jobless ) {
					++$ctx['counts']['no_job'];
					$report[] = array( $row['line'], __( 'Will be skipped', 'vakanssi' ), self::skip_message( 'no_job' ), $name );
					continue;
				}
				++$ctx['counts']['candidate_only'];
				if ( '' === $identity ) {
					// No address to match by: the row makes a new person.
					++$ctx['counts']['candidate_only_new'];
				} else {
					$ctx['jobless'][ $identity ] = true;
				}
				$this->count_person( $identity, $ctx );
				$report[] = array( $row['line'], __( 'Will be imported', 'vakanssi' ), self::skip_message( 'candidate_only' ), $name );
				continue;
			}

			$fold   = AtsJobs::fold( $data['job_title'] );
			$job_id = $this->jobs->find( $data['job_title'] );
			if ( '' !== $identity ) {
				$cid = isset( $ctx['known'][ $identity ] ) ? (int) $ctx['known'][ $identity ] : 0;
				if ( ( $cid > 0 && $job_id > 0 && isset( $ctx['has_app'][ $cid . ':' . $job_id ] ) ) || isset( $ctx['seen_pair'][ $identity . '|' . $fold ] ) ) {
					++$ctx['counts']['duplicates'];
					$report[] = array( $row['line'], __( 'Will be skipped', 'vakanssi' ), self::skip_message( 'duplicate' ), $name );
					continue;
				}
				$ctx['seen_pair'][ $identity . '|' . $fold ] = true;
			}

			++$ctx['counts']['applications'];
			if ( '' !== $identity ) {
				$ctx['applies'][ $identity ] = true;
			}
			$this->count_person( $identity, $ctx );
			if ( array() !== $warnings ) {
				$report[] = array( $row['line'], __( 'Will be imported', 'vakanssi' ), self::messages( $warnings ), $name );
			}

			if ( ! isset( $ctx['jobs'][ $fold ] ) ) {
				if ( count( $ctx['jobs'] ) >= self::MAX_JOB_TITLES ) {
					$ctx['error'] = 'too_many_jobs';
					return;
				}
				$ctx['jobs'][ $fold ] = array(
					'title'  => $data['job_title'],
					'job_id' => $job_id,
					'rows'   => 0,
				);
			}
			++$ctx['jobs'][ $fold ]['rows'];

			if ( $data['disqualified'] ) {
				++$ctx['counts']['disqualified'];
			} else {
				$stage_fold = AtsStages::fold( $data['stage'] );
				if ( ! isset( $ctx['stages'][ $stage_fold ] ) ) {
					if ( count( $ctx['stages'] ) >= self::MAX_STAGE_VALUES ) {
						$ctx['error'] = 'too_many_stages';
						return;
					}
					$ctx['stages'][ $stage_fold ] = array(
						'value' => $data['stage'],
						'rows'  => 0,
					);
				}
				++$ctx['stages'][ $stage_fold ]['rows'];
			}

			if ( '' !== $data['applied_at'] && $data['applied_at'] < $cutoff ) {
				++$ctx['counts']['retention_utc'];
			}
			$site_date = false !== $date_at && isset( $row['cells'][ $date_at ] ) ? AtsColumnMap::parse_date( $row['cells'][ $date_at ], $site ) : '';
			if ( is_string( $site_date ) && '' !== $site_date && $site_date < $cutoff ) {
				++$ctx['counts']['retention_site'];
			}
		}

		AtsReport::append( $report_path, $report );
	}

	/**
	 * Look up which addresses already belong to a person here, and which jobs
	 * those people applied to. Two queries per chunk.
	 *
	 * @param string[]             $identities Normalised addresses not yet looked up.
	 * @param array<string, mixed> $ctx        Context (by reference).
	 * @return void
	 */
	private function load_people( array $identities, array &$ctx ) {
		global $wpdb;

		if ( array() === $identities ) {
			return;
		}
		foreach ( $identities as $identity ) {
			$ctx['known'][ $identity ] = 0;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom tables; one read per 500-row chunk of an admin dry run, must be fresh.
		$found = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, email_normalized FROM %i WHERE email_normalized IN (' . implode( ',', array_fill( 0, count( $identities ), '%s' ) ) . ')',
				array_merge( array( vakanssi_table( 'candidates' ) ), $identities )
			),
			ARRAY_A
		);
		$ids   = array();
		foreach ( $found as $candidate ) {
			$ctx['known'][ (string) $candidate['email_normalized'] ] = (int) $candidate['id'];
			$ids[] = (int) $candidate['id'];
		}
		if ( array() === $ids ) {
			return;
		}
		$pairs = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT candidate_id, job_id FROM %i WHERE candidate_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( vakanssi_table( 'applications' ) ), $ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		foreach ( $pairs as $pair ) {
			$ctx['has_app'][ (int) $pair['candidate_id'] . ':' . (int) $pair['job_id'] ] = true;
		}
	}

	/**
	 * Count a person once: new or already here.
	 *
	 * @param string               $identity Normalised address, '' for none.
	 * @param array<string, mixed> $ctx      Context (by reference).
	 * @return void
	 */
	private function count_person( $identity, array &$ctx ) {
		if ( '' === $identity ) {
			++$ctx['counts']['new_candidates'];
			return;
		}
		if ( ! isset( $ctx['persons'][ $identity ] ) ) {
			$ctx['persons'][ $identity ] = ! empty( $ctx['known'][ $identity ] ) ? 'matched' : 'new';
		}
	}

	/*
	---------------------------------------------------------------------
	 * Import
	 * ------------------------------------------------------------------- */

	/**
	 * Run import batches until the file ends or the time budget is spent.
	 *
	 * The user's lock is held for the whole request (no upload, check, stop
	 * or erasure of this user's import can land in between, so the saves
	 * below need no comparison), and the site-wide batch lock inside it.
	 * Both are released before this returns, so the caller can redirect
	 * (and exit) after; a fatal error releases them from WordPress's error
	 * page or a shutdown function (see {@see release_held()}). Takeover
	 * caveat: ImportLock::release() deletes a lock whoever holds it now, so
	 * a request that ran past ImportLock::STALE_AFTER and was taken over
	 * deletes the new holder's lock when it ends. Left as is: release() is
	 * shared with the other importers.
	 *
	 * The state is read only once both are held, and from
	 * the database rather than this request's option cache: a copy read
	 * before could be from before another request's batches, and running on
	 * it would import from an old cursor and write old totals over the new
	 * ones.
	 *
	 * @param int           $user_id Importing user (author of the notes), whose
	 *                               saved state (checked or importing) is run.
	 * @param int           $budget  Seconds to keep starting batches.
	 * @param callable|null $prepare Applied to a state still at the check step
	 *                               (the check screen's choices), and saved,
	 *                               under the lock before the first batch.
	 *                               Returns the state, or an error code
	 *                               string to run nothing.
	 * @return array{state: array<string, mixed>, error: string}
	 */
	public function run( $user_id, $budget = 10, $prepare = null ) {
		if ( ! AtsState::lock( (int) $user_id ) ) {
			return array(
				'state' => AtsState::get( (int) $user_id ),
				'error' => 'busy',
			);
		}

		$this->held_user = (int) $user_id;
		add_filter( 'wp_php_error_args', array( $this, 'release_on_fatal_error' ) );
		if ( ! $this->on_shutdown ) {
			register_shutdown_function( array( $this, 'release_held' ) );
			$this->on_shutdown = true;
		}

		try {
			if ( ! ImportLock::acquire( self::KEY ) ) {
				return array(
					'state' => AtsState::get( (int) $user_id ),
					'error' => 'locked',
				);
			}
			$this->held_batch = true;

			try {
				return $this->run_locked( (int) $user_id, $budget, $prepare );
			} finally {
				$this->held_batch = false;
				ImportLock::release( self::KEY );
			}
		} finally {
			$this->held_user = 0;
			remove_filter( 'wp_php_error_args', array( $this, 'release_on_fatal_error' ) );
			AtsState::unlock( (int) $user_id );
		}
	}

	/**
	 * Hooked to `wp_php_error_args` while {@see run()} holds its locks:
	 * release them on WordPress's fatal-error page, before its wp_die(),
	 * which stops every later shutdown function when its handler exits.
	 *
	 * @param array<string, mixed> $args wp_die() arguments.
	 * @return array<string, mixed> The same arguments.
	 */
	public function release_on_fatal_error( $args ) {
		$this->release_held();

		return $args;
	}

	/**
	 * After a fatal error: release the locks {@see run()} still holds, and
	 * nothing else. Also registered as a shutdown function, for sites without
	 * WordPress's fatal-error page (WP_DISABLE_FATAL_ERROR_HANDLER, or a
	 * php-error.php drop-in, which does not apply the filter). Neither runs
	 * when recovery mode redirects and exits first or a
	 * fatal-error-handler.php drop-in handler exits: the locks then go stale
	 * after ImportLock::STALE_AFTER.
	 *
	 * Nothing is rolled back or written here. While a batch's transaction is
	 * open nothing is released either: the release would be written inside
	 * that transaction, which nobody commits (committing would keep half a
	 * batch), so the server rolls it back with the batch when the dying
	 * request's connection closes, and the release with it. The locks then
	 * go stale after ImportLock::STALE_AFTER, and the import continues from
	 * the last batch that committed.
	 *
	 * @return void
	 */
	public function release_held() {
		if ( null !== $this->batch_tx && $this->batch_tx->is_active() ) {
			return;
		}
		remove_filter( 'wp_php_error_args', array( $this, 'release_on_fatal_error' ) );
		if ( $this->held_batch ) {
			$this->held_batch = false;
			ImportLock::release( self::KEY );
		}
		if ( $this->held_user > 0 ) {
			AtsState::unlock( $this->held_user );
			$this->held_user = 0;
		}
	}

	/**
	 * The body of {@see run()}, with both locks held.
	 *
	 * @param int           $user_id Importing user.
	 * @param int           $budget  Seconds to keep starting batches.
	 * @param callable|null $prepare See {@see run()}.
	 * @return array{state: array<string, mixed>, error: string}
	 */
	private function run_locked( $user_id, $budget, $prepare ) {
		$state = AtsState::get( (int) $user_id, true );
		$phase = isset( $state['phase'] ) ? (string) $state['phase'] : '';
		if ( 'done' === $phase ) {
			// Another request finished it while this one waited.
			return array(
				'state' => $state,
				'error' => '',
			);
		}
		if ( ! in_array( $phase, array( 'checked', 'importing' ), true ) ) {
			// Gone (cancelled, erased, cleaned up), or back at the column
			// step since the page that posted this was loaded.
			return array(
				'state' => $state,
				'error' => '' === $phase ? 'expired' : 'moved_on',
			);
		}
		if ( 'checked' === $phase && '' !== (string) $state['check']['error'] ) {
			// A check that found the file cannot be imported, saved by
			// another request after the caller's first look.
			return array(
				'state' => $state,
				'error' => (string) $state['check']['error'],
			);
		}
		if ( 'checked' === $phase && null !== $prepare ) {
			// The check screen's choices, applied to the fresh state. A
			// request whose choices cannot apply (no retention choice
			// posted, a page drawn from another check) gets an error code
			// back and runs nothing.
			$prepared = call_user_func( $prepare, $state );
			if ( ! is_array( $prepared ) ) {
				return array(
					'state' => $state,
					'error' => is_string( $prepared ) && '' !== $prepared ? $prepared : 'retention_choice',
				);
			}
			$state = $prepared;
			if ( ! AtsState::save( (int) $user_id, $state ) ) {
				return array(
					'state' => $state,
					'error' => 'choices_not_saved',
				);
			}
		}
		if ( empty( $state['cursor'] ) ) {
			// Nothing here is saved until the first rows commit: until
			// then the stored state stays the checked one, with the
			// check's report and the choices, so a first batch that fails
			// leaves the check screen as it was.
			$state['cursor']       = array(
				'offset' => (int) $state['data_offset'],
				'line'   => (int) $state['data_line'],
				'rows'   => 0,
			);
			$state['totals']       = array_fill_keys( self::TOTALS, 0 );
			$state['phase']        = 'importing';
			$state['report_fresh'] = false;
		}

		$deadline = microtime( true ) + max( 1, (int) $budget );
		do {
			$result = $this->run_batch( $state, (int) $user_id );
			if ( '' !== $result['error'] ) {
				return $result;
			}
			$state = $result['state'];
		} while ( 'done' !== $state['phase'] && microtime( true ) < $deadline );

		return array(
			'state' => $state,
			'error' => '',
		);
	}

	/**
	 * One batch: all its rows in one transaction with the cursor and the map.
	 *
	 * When that transaction fails it is rolled back whole, and the batch's
	 * rows are tried again one at a time, each in its own transaction. A row
	 * that fails on its own is left out, counted (`not_saved`) and reported
	 * with the database's reason, and the import goes on. A failure to save
	 * the import's own cursor or map is no row's fault: the import stops
	 * there (`batch_failed`), after the last row that committed.
	 *
	 * @param array<string, mixed> $state   State.
	 * @param int                  $user_id Importing user.
	 * @return array{state: array<string, mixed>, error: string}
	 */
	private function run_batch( array $state, $user_id ) {
		$path = $this->store->path( isset( $state['file'] ) ? $state['file'] : '' );
		if ( false === $path ) {
			return array(
				'state' => $state,
				'error' => 'expired',
			);
		}

		$headers = (array) $state['headers'];
		$reader  = new AtsReader( $path, (string) $state['delimiter'], (int) $state['cursor']['offset'], (int) $state['cursor']['line'], count( $headers ) );
		$rows    = array();
		$size    = self::batch_size();
		for ( $i = 0; $i < $size; $i++ ) {
			$row = $reader->next();
			if ( null === $row ) {
				break;
			}
			$row['end'] = array(
				'offset' => $reader->offset(),
				'line'   => $reader->line(),
			);
			$rows[]     = $row;
		}
		$reader->close();

		if ( array() === $rows ) {
			return array(
				'state' => $this->finish( $state, $user_id ),
				'error' => '',
			);
		}

		$whole = $this->commit_rows( $rows, $state, $user_id );
		if ( '' === $whole['failed'] ) {
			return array(
				'state' => $whole['state'],
				'error' => '',
			);
		}

		foreach ( $rows as $row ) {
			$one = $this->commit_rows( array( $row ), $state, $user_id );
			if ( '' === $one['failed'] ) {
				$state = $one['state'];
				continue;
			}
			if ( 'row' === $one['failed'] ) {
				$one = $this->commit_rows( array( $row ), $state, $user_id, $one['reason'] );
			}
			if ( '' !== $one['failed'] ) {
				return array(
					'state' => $state,
					'error' => 'batch_failed',
				);
			}
			$state = $one['state'];
		}

		return array(
			'state' => $state,
			'error' => '',
		);
	}

	/**
	 * Import rows (or record one as not saved) in one transaction, with the
	 * map shards they add, the cursor after the last of them and the totals.
	 *
	 * @param array<int, array<string, mixed>> $rows      Rows, each with its `end` position.
	 * @param array<string, mixed>             $state     State before them.
	 * @param int                              $user_id   Importing user.
	 * @param string|null                      $not_saved When a string, the one row is not imported but recorded as not saved, with this reason.
	 * @return array{state: array<string, mixed>, failed: string, reason: string} `failed` is '' (committed), `row` or `bookkeeping`.
	 * @throws \RuntimeException Internally only, to roll the transaction back; it is caught here.
	 */
	private function commit_rows( array $rows, array $state, $user_id, $not_saved = null ) {
		$shards  = array();
		$dirty   = array();
		$report  = array();
		$viewed  = array();
		$failing = 'row';
		$tx      = new Transaction( 'ats_import_batch' );
		// Read by release_held() after a fatal error.
		$this->batch_tx = $tx;

		try {
			if ( null === $not_saved ) {
				foreach ( $rows as $row ) {
					$this->import_row( $row, $state, $user_id, $shards, $dirty, $report, $viewed );
				}
				// Imported history is not news: marked viewed together, without
				// one `vakanssi/application/viewed` per row.
				if ( ! ( new ApplicationMetaRepository() )->add_many( $viewed, ViewTracker::META_KEY, gmdate( 'Y-m-d H:i:s' ) ) ) {
					throw new \RuntimeException( 'viewed' );
				}
			} else {
				$row = $rows[0];
				++$state['totals']['not_saved'];
				$report[] = array( $row['line'], __( 'Could not be saved', 'vakanssi' ), $not_saved, self::display_name( $this->normalise_row( $row, $state )['data'] ) );
			}

			$failing = 'bookkeeping';
			foreach ( array_keys( $dirty ) as $option ) {
				// A dirty shard gained an entry, so an unchanged-value false cannot occur.
				if ( ! vakanssi_update_option( $option, $shards[ $option ], false ) ) {
					throw new \RuntimeException( 'map' );
				}
			}
			$last                  = $rows[ count( $rows ) - 1 ];
			$state['cursor']       = array(
				'offset' => (int) $last['end']['offset'],
				'line'   => (int) $last['end']['line'],
				'rows'   => (int) $state['cursor']['rows'] + count( $rows ),
			);
			$fresh                 = empty( $state['report_fresh'] );
			$state['report_fresh'] = true;
			if ( ! AtsState::save( $user_id, $state ) ) {
				throw new \RuntimeException( 'state' );
			}
			if ( ! $tx->commit() ) {
				throw new \RuntimeException( 'commit' );
			}
		} catch ( \Throwable $e ) {
			$reason = self::failure_reason( $e );
			$tx->rollback();
			// The rollback reverts the rows; the option and post caches do
			// not know, so the next read must go to the database.
			foreach ( array_merge( array_keys( $dirty ), array( AtsState::OPTION_PREFIX . (int) $user_id ) ) as $option ) {
				wp_cache_delete( 'vakanssi_' . $option, 'options' );
			}
			wp_cache_delete( 'notoptions', 'options' );
			$this->jobs->reset();

			return array(
				'state'  => $state,
				'failed' => $failing,
				'reason' => $reason,
			);
		}

		$report_path = $this->store->path( isset( $state['report'] ) ? $state['report'] : '' );
		if ( false !== $report_path ) {
			if ( $fresh ) {
				// The first rows of this import committed: the check's report
				// gives way to the import's, and an earlier import's log goes.
				AtsReport::start( $report_path );
				delete_option( 'vakanssi_import_log_' . self::KEY );
			}
			AtsReport::append( $report_path, $report );
		}

		return array(
			'state'  => $state,
			'failed' => '',
			'reason' => '',
		);
	}

	/**
	 * Why a row could not be saved, in plain words for the report. The
	 * database's own message is developer text and never shown: the common
	 * refusals get a sentence, anything else a general one.
	 *
	 * @param \Throwable $e What stopped it.
	 * @return string
	 */
	private static function failure_reason( \Throwable $e ) {
		global $wpdb;

		$database = (string) $wpdb->last_error;
		if ( '' !== $database ) {
			// MySQL 1406 "Data too long for column", 1366 "Incorrect string
			// value", and wpdb's own refusal before the query ("Processing
			// the value ... may be too long or contains invalid data").
			if ( 1 === preg_match( '/too long|Incorrect (?:string|integer|decimal|date|datetime) value|Processing the values? for the following fields? failed/i', $database ) ) {
				return __( 'The database refused this row: a value is too long or not valid.', 'vakanssi' );
			}
			// MySQL 1062.
			if ( false !== stripos( $database, 'Duplicate entry' ) ) {
				return __( 'The database refused this row: it would duplicate a record already saved.', 'vakanssi' );
			}

			return __( 'The database refused this row.', 'vakanssi' );
		}
		$parts = array(
			'candidate'   => __( 'The person could not be saved.', 'vakanssi' ),
			'job'         => __( 'The draft job could not be created.', 'vakanssi' ),
			'application' => __( 'The application could not be saved.', 'vakanssi' ),
			'note'        => __( 'The imported note could not be saved.', 'vakanssi' ),
			'details'     => __( 'The differing name or phone could not be kept.', 'vakanssi' ),
			'viewed'      => __( 'The application could not be marked as seen.', 'vakanssi' ),
			'tags'        => __( 'A tag could not be saved.', 'vakanssi' ),
		);
		$code  = $e->getMessage();
		if ( isset( $parts[ $code ] ) ) {
			return $parts[ $code ];
		}

		/* translators: %s: the error message. */
		return sprintf( __( 'An error stopped it: %s', 'vakanssi' ), sanitize_text_field( $code ) );
	}

	/**
	 * One row's cells normalised with the state's map and time zone.
	 *
	 * @param array<string, mixed> $row   Row.
	 * @param array<string, mixed> $state State.
	 * @return array{data: array<string, mixed>, problems: string[]}
	 */
	private function normalise_row( array $row, array $state ) {
		$timezone = isset( $state['timezone'] ) && 'site' === $state['timezone'] ? wp_timezone() : new \DateTimeZone( 'UTC' );

		return AtsColumnMap::normalise( $row['cells'], (array) $state['map'], (array) $state['headers'], (string) $state['preset'], $timezone );
	}

	/**
	 * Import one row.
	 *
	 * @param array<string, mixed>               $row     Row.
	 * @param array<string, mixed>               $state   State (totals updated, by reference).
	 * @param int                                $user_id Importing user.
	 * @param array<string, array<string, int>>  $shards  Loaded shards (by reference).
	 * @param array<string, bool>                $dirty   Shards to write (by reference).
	 * @param array<int, array<int, int|string>> $report  Report rows (by reference).
	 * @param int[]                              $viewed  Applications created (by reference).
	 * @return void
	 * @throws \RuntimeException When a write fails, so the transaction rolls back.
	 */
	private function import_row( array $row, array &$state, $user_id, array &$shards, array &$dirty, array &$report, array &$viewed ) {
		$preset   = (string) $state['preset'];
		$n        = $this->normalise_row( $row, $state );
		$data     = $n['data'];
		$name     = self::display_name( $data );
		$totals   = &$state['totals'];
		$warnings = array_diff( $n['problems'], array( 'no_identity', 'too_long_for_column' ) );
		$done     = __( 'Imported', 'vakanssi' );
		$skipped  = __( 'Skipped', 'vakanssi' );

		if ( array() !== $n['problems'] ) {
			++$totals['problems'];
		}
		if ( in_array( 'no_identity', $n['problems'], true ) ) {
			++$totals['invalid'];
			$report[] = array( $row['line'], $skipped, AtsColumnMap::problem_message( 'no_identity' ), $name );
			return;
		}

		$key   = self::row_key( $preset, $data );
		$shard = self::shard_option( $key );
		if ( $this->in_map( $key, $shards ) ) {
			++$totals['already_imported'];
			$report[] = array( $row['line'], $skipped, self::skip_message( 'already_imported' ), $name );
			return;
		}

		if ( in_array( 'too_long_for_column', $n['problems'], true ) ) {
			++$totals['not_saved'];
			$report[] = array( $row['line'], __( 'Could not be saved', 'vakanssi' ), AtsColumnMap::problem_message( 'too_long_for_column' ), $name );
			return;
		}

		if ( '' === $data['job_title'] ) {
			if ( ! self::keeps_jobless_rows() ) {
				++$totals['no_job'];
				$report[] = array( $row['line'], $skipped, self::skip_message( 'no_job' ), $name );
				return;
			}
			$person = $this->upsert_person( $data );
			$this->add_tags( $person['id'], $data['tags'] );
			$shards[ $shard ][ $key ] = 0;
			$dirty[ $shard ]          = true;
			++$totals['candidate_only'];
			$totals['candidates_created'] += $person['created'] ? 1 : 0;
			$report[]                      = array( $row['line'], $done, trim( self::skip_message( 'candidate_only' ) . ' ' . self::messages( $warnings ) ), $name );
			return;
		}

		// A duplicate is told before anything is written, so a skipped row
		// leaves the stored person exactly as it was.
		$job_id   = $this->jobs->find( $data['job_title'] );
		$identity = EmailIdentity::normalize( (string) $data['email'] );
		$known    = '' !== $identity ? $this->candidates->find_by_identity( $identity ) : null;
		if ( $known && $job_id > 0 && $this->has_application( (int) $known['id'], $job_id ) ) {
			++$totals['duplicates'];
			$report[] = array( $row['line'], $skipped, self::skip_message( 'duplicate' ), $name );
			return;
		}

		$template = $this->stages->for_job( 0 );
		$stages   = $job_id > 0 ? $this->stages->for_job( $job_id ) : $template;
		$stage    = $this->stage_for( $data, $state, $template, $stages );

		$payload = array(
			'imported_from'   => AtsColumnMap::source_for( '', $preset ),
			'source_id'       => $data['external_id'],
			'original_stage'  => $data['stage'],
			'original_source' => $data['source_original'],
			'disqualified'    => (bool) $data['disqualified'],
		);
		if ( '' !== $data['job_external_id'] ) {
			$payload['job_source_id'] = $data['job_external_id'];
		}
		if ( '' !== $data['cv_file'] ) {
			$payload['cv_file'] = $data['cv_file'];
		}
		if ( '' !== $data['email_refused'] ) {
			$payload += AbstractSource::unusable_email_payload( $data['email_refused'], '' );
		}

		$from_import = isset( $state['retention'] ) && 'import' === $state['retention'];
		$title       = $job_id > 0 ? (string) get_the_title( $job_id ) : (string) $data['job_title'];
		$application = array(
			'job_id'          => $job_id,
			'job_title'       => $title,
			'candidate_id'    => $known ? (int) $known['id'] : 0,
			'stage_id'        => (int) $stage['id'],
			'status'          => $this->stages->status_for_type( (string) $stage['type'] ),
			'source'          => $data['source'],
			'payload'         => (string) wp_json_encode( $payload ),
			'retention_until' => AbstractSource::retention_until_from( $from_import ? '' : $data['applied_at'] ),
		);
		if ( '' !== $data['applied_at'] ) {
			$application['created_at'] = $data['applied_at'];
		}

		// Asked before anything is written: a vetoed row leaves no person and
		// no draft job behind. A job or person this row would create has id 0
		// here (and the title from the file); both are filled in after.
		/** This filter is documented in src/Modules/Import/Sources/AbstractSource.php */
		$filtered = apply_filters( 'vakanssi/import/row', $application, self::KEY, 'applications' );
		if ( null === $filtered || false === $filtered ) {
			++$totals['vetoed'];
			$report[] = array( $row['line'], $skipped, __( 'Skipped by a vakanssi/import/row callback.', 'vakanssi' ), $name );
			return;
		}
		$application = is_array( $filtered ) ? $filtered : $application;

		if ( $job_id <= 0 ) {
			$job_id = $this->jobs->find_or_create( $data['job_title'], $data['job_external_id'] );
			if ( $job_id <= 0 ) {
				throw new \RuntimeException( 'job' );
			}
			++$totals['jobs_created'];
			if ( empty( $application['job_id'] ) ) {
				$application['job_id'] = $job_id;
			}
			if ( ! isset( $application['job_title'] ) || $title === $application['job_title'] ) {
				$application['job_title'] = (string) get_the_title( $job_id );
			}
		}

		$person = $this->upsert_person( $data );
		if ( empty( $application['candidate_id'] ) ) {
			$application['candidate_id'] = $person['id'];
		}

		$application_id = (int) $this->applications->insert( $application );
		if ( $application_id <= 0 ) {
			throw new \RuntimeException( 'application' );
		}
		$viewed[] = $application_id;

		$body = AtsColumnMap::note_body( $data, $preset );
		if ( '' !== $body ) {
			$note = ( new NoteRepository() )->insert(
				array(
					'application_id' => $application_id,
					'user_id'        => (int) $user_id,
					'body'           => $body,
					'mentions'       => '[]',
				)
			);
			if ( (int) $note <= 0 ) {
				throw new \RuntimeException( 'note' );
			}
		}

		if ( array() !== $person['differing'] && ! ( new CaptureService() )->keep_submitted_details( $application_id, $person['differing'], $person['resubmitted'] ) ) {
			throw new \RuntimeException( 'details' );
		}
		$this->add_tags( $person['id'], $data['tags'] );

		$shards[ $shard ][ $key ] = $application_id;
		$dirty[ $shard ]          = true;
		++$totals['applications'];
		$totals['candidates_created'] += $person['created'] ? 1 : 0;
		if ( array() !== $warnings ) {
			$report[] = array( $row['line'], $done, self::messages( $warnings ), $name );
		}
	}

	/**
	 * The stage a row goes to: the lost stage when disqualified, else the
	 * one chosen for its value on the check step (or the guess).
	 *
	 * @param array<string, mixed>             $data     Normalised row.
	 * @param array<string, mixed>             $state    State.
	 * @param array<int, array<string, mixed>> $template The template's stages.
	 * @param array<int, array<string, mixed>> $stages   The job's stages.
	 * @return array{id: int, type: string}
	 */
	private function stage_for( array $data, array $state, array $template, array $stages ) {
		if ( $data['disqualified'] ) {
			$stage_id = AtsStages::lost_stage( $stages );
			$stage    = array(
				'id'   => $stage_id,
				'type' => 'open',
			);
			foreach ( $stages as $candidate_stage ) {
				if ( (int) $candidate_stage['id'] === $stage_id ) {
					$stage['type'] = (string) $candidate_stage['type'];
				}
			}

			return $stage;
		}
		$fold   = AtsStages::fold( $data['stage'] );
		$chosen = isset( $state['stage_map'][ $fold ] ) ? (int) $state['stage_map'][ $fold ] : AtsStages::guess( $data['stage'], $template );

		return AtsStages::for_job( $chosen, $template, $stages );
	}

	/**
	 * Add a row's tags to its person, where the candidate tag store runs.
	 *
	 * @param int      $candidate_id Candidate.
	 * @param string[] $tags         Tags from the row.
	 * @return void
	 * @throws \RuntimeException When a tag cannot be saved.
	 */
	private function add_tags( $candidate_id, array $tags ) {
		if ( array() === $tags || ! self::imports_tags() ) {
			return;
		}
	}

	/**
	 * Create or find the person for a row.
	 *
	 * The stored record is never overwritten
	 * ({@see CandidateRepository::upsert_by_identity()} fills only empty
	 * fields); values that differ come back for the "submitted details"
	 * note the apply form keeps.
	 *
	 * @param array<string, mixed> $data Normalised row.
	 * @return array{id: int, created: bool, differing: array<string, string>, resubmitted: string[]}
	 * @throws \RuntimeException When the person cannot be saved.
	 */
	private function upsert_person( array $data ) {
		$person   = array(
			'email'      => (string) $data['email'],
			'first_name' => (string) $data['first_name'],
			'last_name'  => (string) $data['last_name'],
			'phone'      => '' !== (string) $data['phone'] ? CaptureService::imported_phone( (string) $data['phone'] ) : '',
			'source'     => 'imported',
		);
		$identity = EmailIdentity::normalize( $person['email'] );
		$existed  = '' !== $identity && (bool) $this->candidates->find_by_identity( $identity );

		$differing = array();
		$id        = (int) $this->candidates->upsert_by_identity( $person, $differing );
		if ( $id <= 0 ) {
			throw new \RuntimeException( 'candidate' );
		}

		$resubmitted = array();
		foreach ( CandidateRepository::DETAIL_FIELDS as $field ) {
			if ( isset( $person[ $field ] ) && '' !== trim( (string) $person[ $field ] ) ) {
				$resubmitted[] = $field;
			}
		}

		return array(
			'id'          => $id,
			'created'     => ! $existed,
			'differing'   => (array) $differing,
			'resubmitted' => $resubmitted,
		);
	}

	/**
	 * Whether a person already has an application, of any status, to a job.
	 *
	 * @param int $candidate_id Candidate.
	 * @param int $job_id       Job.
	 * @return bool
	 */
	private function has_application( $candidate_id, $job_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; must be fresh inside the batch transaction.
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE job_id = %d AND candidate_id = %d LIMIT 1',
				vakanssi_table( 'applications' ),
				(int) $job_id,
				(int) $candidate_id
			)
		);
	}

	/**
	 * Mark the import done, log PII-free totals, and fire completion once.
	 *
	 * @param array<string, mixed> $state   State.
	 * @param int                  $user_id Importing user.
	 * @return array<string, mixed>
	 */
	private function finish( array $state, $user_id ) {
		$totals            = (array) $state['totals'] + array_fill_keys( self::TOTALS, 0 );
		$state['phase']    = 'done';
		$state['finished'] = time();
		AtsState::save( $user_id, $state );

		$log = new ImportLog( self::KEY );
		$log->add(
			sprintf(
				/* translators: 1: name of the other system, 2: applications imported, 3: new candidates, 4: jobs created as drafts. */
				__( 'Import from %1$s finished: %2$d applications, %3$d new candidates, %4$d draft jobs.', 'vakanssi' ),
				AtsColumnMap::system_name( (string) $state['preset'] ),
				(int) $totals['applications'],
				(int) $totals['candidates_created'],
				(int) $totals['jobs_created']
			)
		);
		$log->add(
			sprintf(
				/* translators: 1: rows already imported, 2: duplicate applications, 3: rows with no job, 4: rows that could not be read. */
				__( 'Skipped: %1$d already imported, %2$d already applied to that job, %3$d with no job, %4$d with no name or email.', 'vakanssi' ),
				(int) $totals['already_imported'],
				(int) $totals['duplicates'],
				(int) $totals['no_job'],
				(int) $totals['invalid']
			)
		);
		$lines = $log->added();
		$log->flush();

		// Imported applications change what the careers checks and the menu count read.
		delete_transient( 'vakanssi_careers_verify' );

		$read = (int) $state['cursor']['rows'];

		/**
		 * This action is documented in src/Modules/Import/ImportRunner.php.
		 * The summary has the runner's keys (docs/HOOKS.md #85) with this
		 * import's honest values: one pass over rows, so the jobs keys
		 * count the draft jobs it created and the apps keys count rows
		 * (`apps_skipped` = rows that added no application, a candidate-only
		 * row included). Its own totals follow.
		 */
		do_action(
			'vakanssi/import/completed',
			self::KEY,
			array(
				'source'        => self::KEY,
				'phase'         => 'done',
				'jobs_done'     => (int) $totals['jobs_created'],
				'jobs_total'    => (int) $totals['jobs_created'],
				'apps_done'     => $read,
				'apps_total'    => $read,
				'jobs_imported' => (int) $totals['jobs_created'],
				'apps_imported' => (int) $totals['applications'],
				'jobs_skipped'  => 0,
				'apps_skipped'  => $read - (int) $totals['applications'],
				'finished'      => true,
				'log'           => $lines,
			) + $totals
		);

		return $state;
	}

	/**
	 * Whether a key is in the map, loading its shard once.
	 *
	 * @param string                            $key    Map key.
	 * @param array<string, array<string, int>> $shards Loaded shards (by reference).
	 * @return bool
	 */
	private function in_map( $key, array &$shards ) {
		$option = self::shard_option( $key );
		if ( ! array_key_exists( $option, $shards ) ) {
			$stored            = vakanssi_option( $option, array() );
			$shards[ $option ] = is_array( $stored ) ? $stored : array();
		}

		return array_key_exists( $key, $shards[ $option ] );
	}

	/**
	 * The name a report line shows.
	 *
	 * @param array<string, mixed> $data Normalised row.
	 * @return string
	 */
	private static function display_name( array $data ) {
		$name = trim( $data['first_name'] . ' ' . $data['last_name'] );

		return '' !== $name ? $name : (string) ( '' !== $data['email'] ? $data['email'] : $data['email_refused'] );
	}

	/**
	 * Why a row is skipped.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	public static function skip_message( $code ) {
		$messages = array(
			'already_imported' => __( 'Already imported from this file or an earlier one.', 'vakanssi' ),
			'duplicate'        => __( 'This person already has an application to this job.', 'vakanssi' ),
			// The reason is not stored: the check screen words it live, because
			// the module can be switched on between the check and the import.
			'no_job'           => __( 'No job: kept out.', 'vakanssi' ),
			'candidate_only'   => __( 'No job: added as a candidate without an application.', 'vakanssi' ),
		);

		return isset( $messages[ $code ] ) ? $messages[ $code ] : $code;
	}

	/**
	 * Problem codes as one sentence list.
	 *
	 * @param string[] $codes Codes.
	 * @return string
	 */
	private static function messages( array $codes ) {
		return implode( ' ', array_map( array( AtsColumnMap::class, 'problem_message' ), array_values( $codes ) ) );
	}
}
