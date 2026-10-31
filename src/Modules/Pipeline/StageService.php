<?php
/**
 * Pipeline stage service.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Database\Repositories\StageRepository;
use Vakanssi\Support\VisibleText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Owns pipeline stages: seeding the default template, resolving the stages a job
 * uses, and deriving an application's coarse status from the stage it sits in.
 *
 * Stage `type` is the lifecycle bucket — `open` (in progress), `won` (hired), or
 * `lost` (rejected) — and the application's `status` column is derived from it on
 * every move, and re-derived by {@see save_stages()} when an editor changes a
 * stage's type under people who are already standing in it, so the two can never
 * drift apart.
 */
class StageService {

	/**
	 * Colour a stage gets when none was chosen.
	 *
	 * Shared with the stage editor's blank "add a stage" row: the two drifted
	 * once (the picker showed #0d9488, the save fell back to this), so a row
	 * saved without touching the picker came back a different teal than it had
	 * displayed.
	 */
	const DEFAULT_COLOR = '#0f766e';

	const TYPE_OPEN = 'open';
	const TYPE_WON  = 'won';
	const TYPE_LOST = 'lost';

	/**
	 * Stable identity of the default "Interview" stage.
	 *
	 * Default stages are seeded with their `key` as the slug (never a
	 * `sanitize_title()` of the TRANSLATED name), so this value is the same on a
	 * Hebrew install as on an English one. Resolve the stage with
	 * {@see interview_stage()} rather than comparing this constant by hand.
	 */
	const KEY_INTERVIEW = 'interview';

	/**
	 * Stage repository.
	 *
	 * @var StageRepository
	 */
	private $stages;

	/**
	 * Per-request cache of resolved stages, keyed by job id.
	 *
	 * @var array<int, array<int, array<string, mixed>>>
	 */
	private $cache = array();

	/**
	 * Per-request memo of single stages resolved by id (null = looked up and
	 * genuinely absent). Invalidated with {@see $cache} by {@see flush_cache()}.
	 *
	 * @var array<int, array<string, mixed>|null>
	 */
	private $by_id = array();

	/**
	 * Constructor.
	 *
	 * @param StageRepository|null $stages Stage repository.
	 */
	public function __construct( ?StageRepository $stages = null ) {
		$this->stages = $stages ? $stages : new StageRepository();
	}

	/**
	 * The default stage template (used when a job has no custom pipeline).
	 *
	 * `key` is the stage's stable, locale-independent identity — it becomes the
	 * seeded slug, so integrations that bind to a stage (Interviews) work the
	 * same on every locale. `source` is the untranslated English name, kept so
	 * the resolver can still recognise a pipeline that a pre-fix release seeded
	 * with a translated slug. `name` is display only and may be translated.
	 *
	 * @return array<int, array{key: string, source: string, name: string, type: string, color: string}>
	 */
	public static function default_template() {
		return array(
			array(
				'key'    => 'new',
				'source' => 'New',
				'name'   => __( 'New', 'vakanssi' ),
				'type'   => self::TYPE_OPEN,
				'color'  => '#0f766e',
			),
			array(
				'key'    => 'in-review',
				'source' => 'In Review',
				'name'   => __( 'In Review', 'vakanssi' ),
				'type'   => self::TYPE_OPEN,
				'color'  => '#b45309',
			),
			array(
				'key'    => self::KEY_INTERVIEW,
				'source' => 'Interview',
				'name'   => __( 'Interview', 'vakanssi' ),
				'type'   => self::TYPE_OPEN,
				'color'  => '#0b2e29',
			),
			array(
				'key'    => 'offer',
				'source' => 'Offer',
				'name'   => __( 'Offer', 'vakanssi' ),
				'type'   => self::TYPE_OPEN,
				'color'  => '#0a6b4a',
			),
			array(
				'key'    => 'hired',
				'source' => 'Hired',
				'name'   => __( 'Hired', 'vakanssi' ),
				'type'   => self::TYPE_WON,
				'color'  => '#1a7f37',
			),
			array(
				'key'    => 'rejected',
				'source' => 'Rejected',
				'name'   => __( 'Rejected', 'vakanssi' ),
				'type'   => self::TYPE_LOST,
				'color'  => '#b42318',
			),
		);
	}

	/**
	 * Colors retired by the brand alignment, mapped to their replacements in
	 * default_template(). Consumed by migrate_legacy_colors().
	 *
	 * @var array<string, string>
	 */
	const LEGACY_COLORS = array(
		'#2271b1' => '#0f766e', // New: WP-admin blue -> brand teal-700.
		'#8c5e00' => '#b45309', // In Review: dark ochre -> amber-700.
		'#6b21a8' => '#0b2e29', // Interview: purple -> night.
		'#b32d2e' => '#b42318', // Rejected: WP red -> brand red.
	);

	/**
	 * One-time upgrade: re-point stored stage colors that still wear the
	 * retired pre-brand defaults. Only EXACT matches move, so a color a user
	 * picked deliberately is never touched. Hooked on `vakanssi/upgraded`.
	 *
	 * @return int Number of stages updated.
	 */
	public function migrate_legacy_colors() {
		$updated = 0;
		foreach ( $this->stages->all() as $stage ) {
			$color = strtolower( (string) $stage['color'] );
			if ( isset( self::LEGACY_COLORS[ $color ] ) ) {
				$this->stages->update( (int) $stage['id'], array( 'color' => self::LEGACY_COLORS[ $color ] ) );
				++$updated;
			}
		}

		if ( $updated > 0 ) {
			$this->flush_cache();
		}

		return $updated;
	}

	/**
	 * Replace a pipeline's stages with the given ordered set (add / rename /
	 * recolor / retype / reorder / delete in one save).
	 *
	 * Input rows: `{ id?, name, type, color }`. Array order becomes position. A
	 * row with a positive `id` matching an existing stage is updated; a row with
	 * no id is inserted; an existing stage absent from the input is deleted —
	 * but ONLY if no applications sit in it (else the whole save is refused so a
	 * stage's candidates are never orphaned). The pipeline must always keep at
	 * least one `open` stage, and its first stage, where new applications land,
	 * must be `open`. A new row with a blank name (no visible
	 * character, {@see VisibleText}) is ignored; an
	 * existing stage with a blank name refuses the save (`vakanssi_stage_unnamed`),
	 * because absence is the delete signal and a cleared name is not one.
	 *
	 * @param int                             $job_id Pipeline owner (0 = global template).
	 * @param array<int, array<string,mixed>> $input  Ordered stage rows.
	 * @return true|\WP_Error
	 */
	public function save_stages( $job_id, array $input ) {
		$job_id = (int) $job_id;

		$existing     = $this->stages->for_job( $job_id );
		$existing_ids = array_map( 'intval', wp_list_pluck( $existing, 'id' ) );

		$rows = array();
		foreach ( $input as $row ) {
			$name = isset( $row['name'] ) ? sanitize_text_field( (string) $row['name'] ) : '';
			// "Blank" is "no visible character" (VisibleText), not trim():
			// trim() strips ASCII whitespace only, so a name of only a
			// no-break, ideographic or zero-width space used to save as an
			// invisible stage. The stored name is otherwise left exactly as
			// sanitize_text_field() returned it.
			if ( ! VisibleText::has_visible( $name ) ) {
				// A NEW row left blank is the "add a stage" affordance nobody
				// used, and is ignored. An EXISTING stage with its name cleared
				// is not a delete: dropping it here used to remove the stage and
				// report "Pipeline stages saved." (docs audit #26), so a cleared
				// name refuses the whole save instead, before anything is
				// written. Removing a stage is what the Delete box is for; the
				// editor leaves a ticked row out of $input entirely.
				$row_id = isset( $row['id'] ) ? (int) $row['id'] : 0;
				if ( $row_id > 0 && in_array( $row_id, $existing_ids, true ) ) {
					return new \WP_Error( 'vakanssi_stage_unnamed', __( 'Every stage needs a name. To remove a stage, tick its Delete box instead. Nothing was saved.', 'vakanssi' ), array( 'status' => 400 ) );
				}
				continue;
			}
			$type   = ( isset( $row['type'] ) && in_array( $row['type'], array( self::TYPE_OPEN, self::TYPE_WON, self::TYPE_LOST ), true ) ) ? (string) $row['type'] : self::TYPE_OPEN;
			$color  = isset( $row['color'] ) ? sanitize_hex_color( (string) $row['color'] ) : '';
			$rows[] = array(
				'id'    => isset( $row['id'] ) ? (int) $row['id'] : 0,
				'name'  => $name,
				'type'  => $type,
				'color' => $color ? $color : self::DEFAULT_COLOR,
			);
		}

		if ( empty( $rows ) ) {
			return new \WP_Error( 'vakanssi_no_stages', __( 'A pipeline needs at least one stage.', 'vakanssi' ), array( 'status' => 400 ) );
		}
		$has_open = false;
		foreach ( $rows as $r ) {
			if ( self::TYPE_OPEN === $r['type'] ) {
				$has_open = true;
				break;
			}
		}
		if ( ! $has_open ) {
			return new \WP_Error( 'vakanssi_need_open', __( 'Keep at least one open stage; new applicants need an entry stage.', 'vakanssi' ), array( 'status' => 400 ) );
		}
		// New applications land in the FIRST stage whatever its type
		// ({@see first_stage_id()}), so a Won or Lost stage at the top would
		// file every new applicant as hired or rejected the moment they apply.
		// Refused before anything is written, like the checks above.
		if ( self::TYPE_OPEN !== $rows[0]['type'] ) {
			return new \WP_Error( 'vakanssi_first_stage_not_open', self::first_stage_not_open_message(), array( 'status' => 400 ) );
		}

		$kept_ids = array();
		foreach ( $rows as $r ) {
			if ( $r['id'] > 0 ) {
				$kept_ids[] = $r['id'];
			}
		}

		// A stage that is about to be removed must be empty first.
		$apps = new \Vakanssi\Database\Repositories\ApplicationRepository();
		foreach ( $existing as $ex ) {
			if ( ! in_array( (int) $ex['id'], $kept_ids, true ) && $apps->count_for_stage( (int) $ex['id'] ) > 0 ) {
				return new \WP_Error(
					'vakanssi_stage_not_empty',
					sprintf(
						/* translators: %s: stage name. */
						__( 'Move the applications out of “%s” before deleting it.', 'vakanssi' ),
						$ex['name']
					),
					array( 'status' => 409 )
				);
			}
		}

		$tx = new \Vakanssi\Support\Transaction( 'save_stages' );

		// Existing slugs are preserved across renames: integrations bind to a
		// stage by slug (e.g. Interviews finds slug 'interview'), so regenerating
		// the slug on rename would silently break them. Only NEW stages mint a
		// slug from their name.
		$existing_slugs = array();
		$existing_types = array();
		foreach ( $existing as $e ) {
			$existing_slugs[ (int) $e['id'] ] = (string) $e['slug'];
			$existing_types[ (int) $e['id'] ] = (string) $e['type'];
		}

		// Deletions run FIRST, before any insert. A stage removed in this same
		// save frees its slug, and the new-stage slug must be free to reuse it:
		// deleting "Interview" and re-adding it in one save used to mint
		// `interview-2`, permanently breaking the Interviews integration with no
		// UI to recover (the stage editor has no slug field).
		foreach ( $existing as $ex ) {
			if ( ! in_array( (int) $ex['id'], $kept_ids, true ) ) {
				$this->stages->delete( (int) $ex['id'] );
			}
		}

		// Slugs still in use after those deletions — the only ones a new stage
		// must avoid colliding with.
		$taken = array();
		foreach ( $kept_ids as $kept_id ) {
			if ( isset( $existing_slugs[ $kept_id ] ) ) {
				$taken[] = $existing_slugs[ $kept_id ];
			}
		}

		$position = 1;
		foreach ( $rows as $r ) {
			$is_update = $r['id'] > 0 && isset( $existing_slugs[ $r['id'] ] );
			$data      = array(
				'job_id'   => $job_id,
				'name'     => $r['name'],
				'position' => $position,
				'type'     => $r['type'],
				'color'    => $r['color'],
			);
			if ( $is_update ) {
				$this->stages->update( $r['id'], $data );

				// A stage's type is what its occupants MEAN, and `status` is
				// derived from it only at move time (see move()). So retyping a
				// stage used to leave everyone already in it carrying the old
				// meaning: retype "Offer" to won and those candidates stayed
				// `active`, so the Inbox status filter and the board disagreed
				// about the same person. Restate them here, conditionally, so a
				// withdrawal survives.
				$was = isset( $existing_types[ $r['id'] ] ) ? $existing_types[ $r['id'] ] : $r['type'];
				if ( $was !== $r['type'] ) {
					$apps->update_status_for_stage( (int) $r['id'], $this->status_for_type( $was ), $this->status_for_type( $r['type'] ) );
				}
			} else {
				$data['slug'] = $this->unique_slug( $r['name'], $taken );
				$taken[]      = $data['slug'];
				$this->stages->insert( $data );
			}
			++$position;
		}

		$tx->commit();
		$this->flush_cache();

		return true;
	}

	/**
	 * Why a pipeline led by a closed stage is refused. One string for the save
	 * error, the tab's notice and the editor's field error.
	 *
	 * @return string
	 */
	public static function first_stage_not_open_message() {
		return __( 'The first stage must be Open: new applications land there. Move an Open stage to the top, or change this one\'s type. Nothing was saved.', 'vakanssi' );
	}

	/**
	 * The stage editor's field error on a first stage that is not Open, shown
	 * under its Type field by StagesSettingsPage and by settings-pipeline.js
	 * as rows move.
	 *
	 * @return string
	 */
	public static function entry_type_error() {
		return __( 'New applications land in the first stage, so it has to be Open. Move an Open stage above it, or change its type.', 'vakanssi' );
	}

	/**
	 * Mint a slug for a new stage that doesn't collide with existing slugs.
	 *
	 * @param string        $name  Stage name.
	 * @param array<string> $taken Slugs already in use.
	 * @return string
	 */
	private function unique_slug( $name, array $taken ) {
		$base = sanitize_title( $name );
		if ( '' === $base ) {
			$base = 'stage';
		}
		$slug = $base;
		$n    = 2;
		while ( in_array( $slug, $taken, true ) ) {
			$slug = $base . '-' . $n;
			++$n;
		}
		return $slug;
	}

	/**
	 * Ensure the default template stages exist (idempotent — seeded on activation
	 * and self-healed if missing).
	 *
	 * @return void
	 */
	public function ensure_defaults() {
		if ( $this->stages->count_for_job( 0 ) > 0 ) {
			return;
		}

		$position = 1;
		foreach ( self::default_template() as $stage ) {
			$this->stages->insert(
				array(
					'job_id'   => 0,
					'name'     => $stage['name'],
					// Slug comes from the locale-independent `key`, NOT from the
					// translated name: ensure_defaults() runs on admin_init with the
					// textdomain already loaded, so minting it from $stage['name']
					// produced percent-encoded slugs on non-English installs
					// (he_IL "ראיון" -> "%d7%a8%d7%90%d7%99%d7%95%d7%9f") and no
					// install outside English ever had an `interview` stage.
					'slug'     => $stage['key'],
					'position' => $position,
					'type'     => $stage['type'],
					'color'    => $stage['color'],
				)
			);
			++$position;
		}

		$this->flush_cache();
	}

	/**
	 * Drop every per-request memo.
	 *
	 * Called from each of the three writers here ({@see save_stages()},
	 * {@see ensure_defaults()}, {@see migrate_legacy_colors()}), so a
	 * long-lived service (PipelineService, ApplicationService and
	 * CandidateContextService each hold one for the whole request) can never
	 * serve pre-save stage rows afterwards. Both memos are dropped together:
	 * one save can rename a stage that the by-id memo also holds.
	 *
	 * @return void
	 */
	private function flush_cache() {
		$this->cache = array();
		$this->by_id = array();
	}

	/**
	 * The stages a job uses: its own pipeline, or the default template.
	 *
	 * @param int $job_id Job id.
	 * @return array<int, array<string, mixed>>
	 */
	public function for_job( $job_id ) {
		$job_id = (int) $job_id;
		if ( isset( $this->cache[ $job_id ] ) ) {
			return $this->cache[ $job_id ];
		}

		$stages = $this->stages->for_job( $job_id );

		// The template fallback goes back through for_job( 0 ) — i.e. through
		// this same cache — rather than straight to the repository. Almost no
		// site has per-job pipelines yet, so almost every job falls back, and
		// re-reading the template per job cost a SECOND query each: 32 jobs with
		// active applications measured 64 stage queries on one Hiring HQ render
		// where 33 would do. Caching the template under key 0 makes it one.
		if ( empty( $stages ) && 0 !== $job_id ) {
			$stages = $this->for_job( 0 );
		}
		if ( empty( $stages ) ) {
			$this->ensure_defaults();
			$stages = $this->stages->for_job( 0 );
		}

		$this->cache[ $job_id ] = $stages;

		return $stages;
	}

	/**
	 * Warm the per-job cache for a whole set of jobs in one query.
	 *
	 * Rendering N jobs' stages one job at a time is a query per job (two, before
	 * the template fallback was cached). The People list table showed up to six
	 * stage chips for each of 25 people, so a page where every application sat
	 * on a different job resolved 150 pipelines and ran 303 queries.
	 *
	 * Purely an optimisation: any id left unprimed still resolves lazily through
	 * {@see for_job()}, and already-cached ids are never re-read, so priming
	 * twice (or priming after a save) can neither double-count nor go stale in a
	 * way plain for_job() would not.
	 *
	 * @param array<int, mixed> $job_ids Job ids to warm.
	 * @return void
	 */
	public function prime_jobs( array $job_ids ) {
		$wanted = array();
		foreach ( $job_ids as $job_id ) {
			$job_id = (int) $job_id;
			if ( ! isset( $this->cache[ $job_id ] ) ) {
				$wanted[ $job_id ] = true;
			}
		}

		if ( empty( $wanted ) ) {
			return;
		}

		// The template is the fallback for every job without its own pipeline,
		// so it is always part of the batch.
		$wanted[0] = true;

		$grouped = $this->stages->for_jobs( array_keys( $wanted ) );

		// Resolve the template first: the fallback below reads it.
		if ( ! isset( $this->cache[0] ) ) {
			$template = isset( $grouped[0] ) ? $grouped[0] : array();
			if ( $template ) {
				$this->cache[0] = $template;
			}
		}

		foreach ( array_keys( $wanted ) as $job_id ) {
			if ( isset( $this->cache[ $job_id ] ) ) {
				continue;
			}

			$stages = isset( $grouped[ $job_id ] ) ? $grouped[ $job_id ] : array();
			if ( empty( $stages ) ) {
				// Same fallback chain for_job() uses, including the self-healing
				// ensure_defaults() branch when the template itself is missing.
				$stages = $this->for_job( 0 );
			}

			$this->cache[ $job_id ] = $stages;
		}
	}

	/**
	 * The first (entry) stage id for a job.
	 *
	 * @param int $job_id Job id.
	 * @return int
	 */
	public function first_stage_id( $job_id ) {
		$stages = $this->for_job( $job_id );

		return $stages ? (int) $stages[0]['id'] : 0;
	}

	/**
	 * The "offer" stage id for a job: its highest-position OPEN stage — the last
	 * open stage before a won/lost one. 0 when the pipeline has no open stage.
	 *
	 * `for_job()` returns stages ordered by position ascending, so the last OPEN
	 * one encountered wins.
	 *
	 * @param int $job_id Job id (0 = the global template pipeline).
	 * @return int
	 */
	public function offer_stage_id( $job_id ) {
		$id = 0;
		foreach ( $this->for_job( $job_id ) as $stage ) {
			if ( self::TYPE_OPEN === $stage['type'] ) {
				$id = (int) $stage['id'];
			}
		}

		return $id;
	}

	/**
	 * Resolve a job's "Interview" stage — the single seam any integration should
	 * use instead of comparing a magic slug string.
	 *
	 * Hard-coding `'interview' === $stage['slug']` broke twice in the field: once
	 * when a recruiter deleted and re-created the stage (slug became
	 * `interview-2`), and permanently on every non-English install (the slug was
	 * minted from the translated name). This resolver is tolerant of both, in
	 * descending order of confidence, and only ever returns an OPEN stage — an
	 * interview is never a terminal (hired/rejected) step:
	 *
	 *  1. the canonical slug `interview` (default template, English installs);
	 *  2. a deduped variant `interview-N` (created before the same-save deletion
	 *     ordering was fixed);
	 *  3. a name matching the default template's Interview stage, in the current
	 *     locale or in English (pre-fix installs seeded in another language).
	 *
	 * @param int $job_id Job id (0 = the global template pipeline).
	 * @return array<string, mixed>|null The stage row, or null when the pipeline has none.
	 */
	public function interview_stage( $job_id ) {
		$stages = array();
		foreach ( $this->for_job( $job_id ) as $stage ) {
			if ( self::TYPE_OPEN === $stage['type'] ) {
				$stages[] = $stage;
			}
		}

		foreach ( $stages as $stage ) {
			if ( self::KEY_INTERVIEW === (string) $stage['slug'] ) {
				return $stage;
			}
		}

		$prefix = self::KEY_INTERVIEW . '-';
		foreach ( $stages as $stage ) {
			if ( 0 === strpos( (string) $stage['slug'], $prefix ) ) {
				return $stage;
			}
		}

		$names = array();
		foreach ( self::default_template() as $default ) {
			if ( self::KEY_INTERVIEW === $default['key'] ) {
				$names[] = $this->fold( $default['name'] );
				$names[] = $this->fold( $default['source'] );
				break;
			}
		}
		foreach ( $stages as $stage ) {
			if ( in_array( $this->fold( (string) $stage['name'] ), $names, true ) ) {
				return $stage;
			}
		}

		return null;
	}

	/**
	 * Case- and whitespace-insensitive form of a stage name, for matching.
	 *
	 * @param string $name Stage name.
	 * @return string
	 */
	private function fold( $name ) {
		return function_exists( 'mb_strtolower' )
			? mb_strtolower( trim( $name ), 'UTF-8' )
			: strtolower( trim( $name ) );
	}

	/**
	 * Find a single stage row by id.
	 *
	 * @param int $stage_id Stage id.
	 * @return array<string, mixed>|null
	 */
	public function find( $stage_id ) {
		$stage_id = (int) $stage_id;

		if ( array_key_exists( $stage_id, $this->by_id ) ) {
			return $this->by_id[ $stage_id ];
		}

		$this->by_id[ $stage_id ] = $this->stages->find( $stage_id );

		return $this->by_id[ $stage_id ];
	}

	/**
	 * Resolve several stages by id in one query, keyed by id.
	 *
	 * The batched twin of {@see find()}, for callers that hold a list of
	 * `stage_id`s and would otherwise resolve them one row at a time (the GDPR
	 * export named one stage per application). Results feed the same per-id memo
	 * {@see find()} reads, so mixing the two costs at most one query per id.
	 * An id with no stage row is memoized as null and absent from the return.
	 *
	 * @param array<int, mixed> $stage_ids Stage ids.
	 * @return array<int, array<string, mixed>> Stage id => row.
	 */
	public function find_many( array $stage_ids ) {
		$ids  = array_values( array_unique( array_filter( array_map( 'intval', $stage_ids ) ) ) );
		$want = array();
		foreach ( $ids as $id ) {
			if ( ! array_key_exists( $id, $this->by_id ) ) {
				$want[] = $id;
			}
		}

		if ( $want ) {
			$found = $this->stages->find_many( $want );
			foreach ( $want as $id ) {
				// Memoize the misses too, so a stage deleted mid-request is not
				// re-queried once per application that still points at it.
				$this->by_id[ $id ] = isset( $found[ $id ] ) ? $found[ $id ] : null;
			}
		}

		$out = array();
		foreach ( $ids as $id ) {
			if ( null !== $this->by_id[ $id ] ) {
				$out[ $id ] = $this->by_id[ $id ];
			}
		}

		return $out;
	}

	/**
	 * Derive the application status for a stage type.
	 *
	 * @param string $type Stage type.
	 * @return string Application status.
	 */
	public function status_for_type( $type ) {
		switch ( $type ) {
			case self::TYPE_WON:
				return 'hired';
			case self::TYPE_LOST:
				return 'rejected';
			default:
				return 'active';
		}
	}

	/**
	 * Stage list keyed by id (for fast lookups when rendering).
	 *
	 * @param int $job_id Job id.
	 * @return array<int, array<string, mixed>>
	 */
	public function map_for_job( $job_id ) {
		$map = array();
		foreach ( $this->for_job( $job_id ) as $stage ) {
			$map[ (int) $stage['id'] ] = $stage;
		}

		return $map;
	}
}
