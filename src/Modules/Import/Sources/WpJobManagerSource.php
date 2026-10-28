<?php
/**
 * WP Job Manager import source.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Sources;

use Vakanssi\Modules\Import\ImportLog;
use Vakanssi\Modules\Jobs\JobFields;
use Vakanssi\Modules\Jobs\JobTaxonomies;
use Vakanssi\Modules\Jobs\TermNames;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Imports jobs from the "WP Job Manager" plugin.
 *
 * Source model (read-only, works with the plugin deactivated). JOBS ONLY —
 * see {@see self::APPLICATIONS_POST_TYPE} for why applications are not imported.
 *  - jobs are `job_listing` posts with core `_job_*` metas: `_job_location`
 *    (mapped to both the location display label and the location taxonomy),
 *    core salary (`_job_salary` / `_job_salary_currency` / `_job_salary_unit`),
 *    `_job_expires`, `_remote_position`, the `_application` email-or-URL apply
 *    method (an email is preserved as a `mailto:` apply URL), and the
 *    `_filled`/`_featured` flags; plus the taxonomies `job_listing_category`
 *    (→ department) and `job_listing_type` (→ employment types, resolved from
 *    the term label, e.g. "Freelance" → CONTRACTOR). Note core WP Job Manager
 *    ships categories DISABLED by default, so many installs have none.
 *  - WP Job Manager is a multi-company JOB BOARD while Vakanssi manages a
 *    single company: each job's `_company_name` is preserved as
 *    `_vakanssi_import_company` postmeta and logged per job, and finding
 *    more than one distinct company logs a prominent warning once per run.
 */
class WpJobManagerSource extends AbstractSource {

	/**
	 * Source key.
	 */
	const KEY = 'wpjm';

	/**
	 * Source job post type.
	 */
	const JOBS_POST_TYPE = 'job_listing';

	/**
	 * Source application post type.
	 *
	 * Intentionally empty: WP Job Manager core has no applications feature, and
	 * the separate "Applications" add-on's storage shape (meta keys, CV location)
	 * could not be verified against the real add-on. Rather than import
	 * applications through unverified assumptions, this source imports JOBS ONLY.
	 * Re-enable with a verified mapping if add-on migration is ever needed.
	 */
	const APPLICATIONS_POST_TYPE = '';

	/**
	 * Source job taxonomies (fixed names in WP Job Manager).
	 */
	const TAX_CATEGORY = 'job_listing_category';
	const TAX_TYPE     = 'job_listing_type';
	const TAX_REGION   = 'job_listing_region';

	/**
	 * Postmeta key on imported jobs preserving the source job's company name
	 * (WP Job Manager is multi-company; Vakanssi manages a single company).
	 */
	const COMPANY_META = '_vakanssi_import_company';

	/**
	 * Whether the multi-company check ran during this request (the warning
	 * is logged at most once per batch request).
	 *
	 * @var bool
	 */
	private $company_checked = false;

	/**
	 * {@inheritDoc}
	 */
	public function key() {
		return self::KEY;
	}

	/**
	 * `[jobs]` is WP Job Manager's listings shortcode. Its single-job
	 * `[job]` and application-form shortcodes are deliberately absent: only
	 * a LIST competes with our careers page.
	 *
	 * @return string[]
	 */
	public function listing_markers() {
		return array( '[jobs' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'WP Job Manager', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function jobs_post_type() {
		return self::JOBS_POST_TYPE;
	}

	/**
	 * {@inheritDoc}
	 */
	public function applications_post_type() {
		return self::APPLICATIONS_POST_TYPE;
	}

	/*
	---------------------------------------------------------------------
	 * Jobs
	 * ------------------------------------------------------------------- */

	/**
	 * {@inheritDoc}
	 */
	public function import_job( \WP_Post $post, ImportLog $log ) {
		$this->maybe_warn_multi_company( $log );

		// A filled listing is closed hiring — import it as a draft so it never
		// republishes to the careers page or Google for Jobs.
		$filled = self::truthy_meta( get_post_meta( $post->ID, '_filled', true ) );
		$status = $filled ? 'draft' : $post->post_status;

		$new_id = $this->create_job_from_source( $post, $status, $log );
		if ( $new_id <= 0 ) {
			return 0;
		}

		if ( $filled ) {
			$log->add(
				sprintf(
					/* translators: %d: source job id. */
					__( 'Job %d is marked filled; imported closed (draft).', 'vakanssi' ),
					(int) $post->ID
				)
			);
		}

		if ( self::truthy_meta( get_post_meta( $post->ID, '_featured', true ) ) ) {
			$log->add(
				sprintf(
					/* translators: %d: source job id. */
					__( 'Job %d was featured. Vakanssi has no featured flag; noted only.', 'vakanssi' ),
					(int) $post->ID
				)
			);
		}

		$this->assign_terms( $new_id, $this->source_term_names( $post->ID, self::TAX_CATEGORY ), JobTaxonomies::DEPARTMENT, $log );
		$this->assign_terms( $new_id, $this->source_term_names( $post->ID, self::TAX_REGION ), JobTaxonomies::LOCATION, $log );
		$this->assign_employment_types( $new_id, $this->source_term_names( $post->ID, self::TAX_TYPE ), (int) $post->ID, $log );

		$this->map_job_meta( $post, $new_id, $log );
		$this->map_company( $post, $new_id, $log );

		return $new_id;
	}

	/**
	 * Map the source job's `_job_*` metas onto the Vakanssi job model:
	 * location (display label + location taxonomy), core salary, expiry date,
	 * remote workplace, and the apply target (`_application` as an external URL,
	 * or an email preserved as a `mailto:` apply URL).
	 *
	 * @param \WP_Post  $post   Source job post.
	 * @param int       $new_id New Vakanssi job id.
	 * @param ImportLog $log    Import log.
	 * @return void
	 */
	private function map_job_meta( \WP_Post $post, $new_id, ImportLog $log ) {
		$location = sanitize_text_field( (string) get_post_meta( $post->ID, '_job_location', true ) );
		if ( '' !== $location ) {
			// update_post_meta() unslashes; slashed so a backslash survives. A
			// location that cannot be a term ("—") is not shown either; the
			// log line comes from assign_terms() below.
			if ( '' !== TermNames::usable( $location ) ) {
				update_post_meta( $new_id, JobFields::META_DISPLAY_LABEL, wp_slash( $location ) );
			}
			// Core WP Job Manager has no location taxonomy (Regions is an add-on),
			// so the free-text `_job_location` is the only structured location we
			// get — also map it to the Vakanssi location taxonomy so location
			// filtering works, not just the display label.
			$this->assign_terms( $new_id, array( $location ), JobTaxonomies::LOCATION, $log );
		}

		$regions = $this->source_term_names( $post->ID, self::TAX_REGION );
		$this->map_country( $new_id, array_merge( array( $location ), $regions ), $log );

		$this->map_salary( $post, $new_id, $log );

		$expires = get_post_meta( $post->ID, '_job_expires', true );
		if ( '' !== $expires && null !== $expires && ! is_array( $expires ) ) {
			$timestamp = is_numeric( $expires ) ? (int) $expires : strtotime( (string) $expires );
			if ( false === $timestamp || $timestamp <= 0 ) {
				$log->add(
					sprintf(
						/* translators: 1: raw expiry value, 2: source job id. */
						__( 'Unparsable job expiry "%1$s" on job %2$d; skipped.', 'vakanssi' ),
						sanitize_text_field( (string) $expires ),
						(int) $post->ID
					)
				);
			} else {
				update_post_meta( $new_id, JobFields::META_VALID_THROUGH, gmdate( 'Y-m-d', $timestamp ) );
			}
		}

		if ( self::truthy_meta( get_post_meta( $post->ID, '_remote_position', true ) ) ) {
			update_post_meta( $new_id, JobFields::META_WORKPLACE, 'remote' );
		}

		$application = trim( (string) get_post_meta( $post->ID, '_application', true ) );
		if ( '' !== $application ) {
			if ( preg_match( '#^https?://#i', $application ) ) {
				update_post_meta( $new_id, JobFields::META_APPLY_URL, esc_url_raw( $application ) );
			} elseif ( is_email( $application ) ) {
				// WP Job Manager's application method is an email OR a URL. Preserve
				// the email as a mailto: apply target so the "Apply" action still
				// reaches the employer, rather than silently dropping it.
				update_post_meta( $new_id, JobFields::META_APPLY_URL, esc_url_raw( 'mailto:' . sanitize_email( $application ) ) );
			}
		}
	}

	/**
	 * Map WP Job Manager's core salary meta (`_job_salary` amount +
	 * `_job_salary_currency` + `_job_salary_unit`) onto the Vakanssi salary
	 * model as an exact amount. Salary is core meta in current WP Job Manager,
	 * so a stored amount must not be dropped.
	 *
	 * @param \WP_Post  $post   Source job post.
	 * @param int       $new_id New Vakanssi job id.
	 * @param ImportLog $log    Import log.
	 * @return void
	 */
	private function map_salary( \WP_Post $post, $new_id, ImportLog $log ) {
		$amount = trim( (string) get_post_meta( $post->ID, '_job_salary', true ) );
		if ( '' === $amount ) {
			return;
		}

		$currency = strtoupper( sanitize_text_field( (string) get_post_meta( $post->ID, '_job_salary_currency', true ) ) );
		if ( 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			// A salary amount with no valid ISO currency can't form a valid
			// JobPosting salary, and setting an "exact" mode without a currency
			// makes JobEligibility withhold the WHOLE Google-for-Jobs schema.
			// Skip the salary (job stays schema-eligible) and log it, rather
			// than break structured data silently.
			$log->add(
				sprintf(
					/* translators: 1: source job id, 2: raw salary amount. */
					__( 'Job %1$d has a salary (%2$s) but no valid currency; salary not imported.', 'vakanssi' ),
					(int) $post->ID,
					sanitize_text_field( $amount )
				)
			);
			return;
		}

		// `_job_salary` is FREE TEXT in WP Job Manager, so "50000-70000" and
		// "Negotiable DOE" are both ordinary real values. Parse it: a range
		// becomes a real range, a single amount becomes an exact amount, and
		// anything unusable is skipped WITH a log line — storing it raw used to
		// publish "USD 5,000,070,000 per year", and storing an empty amount
		// silently made the job Google-for-Jobs ineligible.
		$parsed = JobFields::parse_salary_amount( $amount, $currency );
		if ( null === $parsed ) {
			$log->add(
				sprintf(
					/* translators: 1: source job id, 2: raw salary amount. */
					__( 'Job %1$d has a salary ("%2$s") that is not a number or a range; salary not imported. Set it by hand to keep the job eligible for Google for Jobs.', 'vakanssi' ),
					(int) $post->ID,
					sanitize_text_field( $amount )
				)
			);
			return;
		}

		// "0" is how real listings say "not disclosed" — importing it as an
		// exact amount published "EUR 0 per year" on the job page and in the
		// Google-for-Jobs baseSalary (a phantom salary). A range reaching 0
		// ("0-70000", i.e. "up to") is kept; an exact zero is skipped + logged.
		if ( 'exact' === $parsed['mode'] && 0.0 === (float) $parsed['min'] ) {
			$log->add(
				sprintf(
					/* translators: %d: source job id. */
					__( 'Job %d has a zero salary, treated as not disclosed; salary not imported.', 'vakanssi' ),
					(int) $post->ID
				)
			);
			return;
		}

		update_post_meta( $new_id, JobFields::META_SALARY_MODE, $parsed['mode'] );
		update_post_meta( $new_id, JobFields::META_SALARY_MIN, $parsed['min'] );
		if ( '' !== $parsed['max'] ) {
			update_post_meta( $new_id, JobFields::META_SALARY_MAX, $parsed['max'] );
		}
		update_post_meta( $new_id, JobFields::META_SALARY_CURRENCY, $currency );

		$unit = strtoupper( sanitize_text_field( (string) get_post_meta( $post->ID, '_job_salary_unit', true ) ) );
		if ( isset( JobFields::salary_units()[ $unit ] ) ) {
			update_post_meta( $new_id, JobFields::META_SALARY_UNIT, $unit );
		}
	}

	/**
	 * Preserve the source job's company: `_vakanssi_import_company` postmeta
	 * plus a per-job log line — Vakanssi manages a single company, so the
	 * original employer must stay traceable after the import.
	 *
	 * @param \WP_Post  $post   Source job post.
	 * @param int       $new_id New Vakanssi job id.
	 * @param ImportLog $log    Import log.
	 * @return void
	 */
	private function map_company( \WP_Post $post, $new_id, ImportLog $log ) {
		$company = sanitize_text_field( (string) get_post_meta( $post->ID, '_company_name', true ) );
		if ( '' === $company ) {
			return;
		}

		// update_post_meta() unslashes; slashed so a backslash in the name survives.
		update_post_meta( $new_id, self::COMPANY_META, wp_slash( $company ) );
		$log->add(
			sprintf(
				/* translators: 1: source job id, 2: company name. */
				__( 'Job %1$d, Company: %2$s.', 'vakanssi' ),
				(int) $post->ID,
				$company
			)
		);
	}

	/**
	 * Log a prominent warning (once per batch request) when the source jobs
	 * span more than one distinct company. Counted with a direct `wp_posts`
	 * join so it also works with the source plugin deactivated, mirroring
	 * {@see \Vakanssi\Modules\Import\SourceRegistry::count_posts_of_type()}.
	 *
	 * @param ImportLog $log Import log.
	 * @return void
	 */
	private function maybe_warn_multi_company( ImportLog $log ) {
		if ( $this->company_checked ) {
			return;
		}
		$this->company_checked = true;

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- unregistered post types are invisible to WP_Query, and a live import scan must not be cached; bounded aggregate read.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT( DISTINCT pm.meta_value ) FROM %i pm INNER JOIN %i p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value <> '' AND p.post_type = %s AND p.post_status NOT IN ( 'trash', 'auto-draft', 'inherit' )",
				array( $wpdb->postmeta, $wpdb->posts, '_company_name', self::JOBS_POST_TYPE )
			)
		);

		if ( $count > 1 ) {
			$log->add(
				sprintf(
					/* translators: %d: number of distinct company names found. */
					__( 'WARNING: %d different companies found. WP Job Manager is a multi-company job board, but Vakanssi manages a single company. Each imported job keeps its original company in the _vakanssi_import_company field.', 'vakanssi' ),
					$count
				)
			);
		}
	}

	/*
	---------------------------------------------------------------------
	 * Applications
	 * ------------------------------------------------------------------- */

	/**
	 * {@inheritDoc}
	 *
	 * No-op: application import is disabled for this source (see
	 * {@see self::APPLICATIONS_POST_TYPE}). Because `applications_post_type()`
	 * returns '', the runner detects zero applications and never calls this — it
	 * exists only to satisfy {@see SourceInterface}. Jobs are imported normally.
	 */
	public function import_application( \WP_Post $post, $target_job_id, ImportLog $log ) {
		unset( $post, $target_job_id, $log );
		return 0;
	}

	/*
	---------------------------------------------------------------------
	 * Pure mapping helpers (unit-tested; no WordPress calls)
	 * ------------------------------------------------------------------- */

	/**
	 * Map a WP Job Manager Applications add-on post status onto a pipeline
	 * stage.
	 *
	 * Currently UNUSED: WP Job Manager application import is disabled (see
	 * {@see self::APPLICATIONS_POST_TYPE}). This pure, unit-tested mapper is
	 * retained so re-enabling a verified add-on import needs no rewrite.
	 *
	 * `$stages` are stage rows (`id`, `name`, `slug`, `type`) ordered by
	 * position — the shape {@see StageService::for_job()} returns. Statuses
	 * are matched semantically:
	 *  - `new`/`publish`/`pending` → the first stage;
	 *  - `interviewed`             → an interview-ish OPEN stage (name/slug
	 *                                containing interview/screen);
	 *  - `offer`                   → an offer-ish OPEN stage;
	 *  - `hired`                   → the first WON-type stage;
	 *  - `archived`                → the first LOST-type stage.
	 *
	 * Anything unmatched falls back to the first stage with `matched` false
	 * so the caller can log it. Pure: safe to call without WordPress loaded.
	 *
	 * @param string                           $post_status Raw source post status.
	 * @param array<int, array<string, mixed>> $stages      Stage rows, ordered by position.
	 * @return array{stage_id: int, type: string, matched: bool}
	 */
	public static function map_status_to_stage( $post_status, array $stages ) {
		$result = self::first_stage_result( $stages );
		if ( 0 === $result['stage_id'] ) {
			return $result;
		}

		$status = strtolower( str_replace( array( '-', '_', ' ' ), '', (string) $post_status ) );

		if ( '' === $status || in_array( $status, array( 'new', 'publish', 'pending' ), true ) ) {
			$result['matched'] = true;
			return $result;
		}

		if ( in_array( $status, array( 'interviewed', 'interviewing', 'interview' ), true ) ) {
			return self::stage_by_keywords( $stages, array( 'interview', 'screen' ), $result );
		}

		if ( in_array( $status, array( 'offer', 'offered' ), true ) ) {
			return self::stage_by_keywords( $stages, array( 'offer' ), $result );
		}

		if ( in_array( $status, array( 'hired', 'selected' ), true ) ) {
			return self::stage_by_type( $stages, 'won', $result );
		}

		if ( in_array( $status, array( 'archived', 'rejected', 'declined' ), true ) ) {
			return self::stage_by_type( $stages, 'lost', $result );
		}

		return $result;
	}

	/**
	 * Whether a WP Job Manager flag meta ('1', 1, true, 'yes', 'on') is set.
	 *
	 * @param mixed $value Raw meta value.
	 * @return bool
	 */
	public static function truthy_meta( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( ! is_scalar( $value ) ) {
			return false;
		}

		$value = strtolower( trim( (string) $value ) );

		return '' !== $value && '0' !== $value && 'no' !== $value && 'false' !== $value && 'off' !== $value;
	}
}
