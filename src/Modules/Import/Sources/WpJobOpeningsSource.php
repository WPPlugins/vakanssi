<?php
/**
 * WP Job Openings import source.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Sources;

use Vakanssi\Database\Repositories\ApplicationMetaRepository;
use Vakanssi\Database\Repositories\ApplicationRepository;
use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Database\Repositories\FileRepository;
use Vakanssi\Modules\Import\ImportLog;
use Vakanssi\Modules\Import\LocationCountry;
use Vakanssi\Modules\Jobs\JobFields;
use Vakanssi\Modules\Jobs\JobPostType;
use Vakanssi\Modules\Jobs\JobTaxonomies;
use Vakanssi\Modules\Pipeline\StageService;
use Vakanssi\Security\ProtectedStorage;
use Vakanssi\Support\EmailIdentity;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Imports jobs and applications from the "WP Job Openings" plugin (AWSM).
 *
 * Source model (read-only, works with the plugin deactivated):
 *  - jobs are `awsm_job_openings` posts; their specifications are user-defined
 *    taxonomies (category/department, location, job type), so terms are mapped
 *    by taxonomy-NAME keywords rather than a fixed list;
 *  - applications are `awsm_job_application` posts linked to the job via
 *    `post_parent`, with applicant details in `awsm_applicant_*` meta and the
 *    resume as a media-library attachment;
 *  - application progress is expressed as the post's raw `post_status`
 *    (`publish` = new, plus WP Job Openings' own `progress`,
 *    `shortlist`, `reject` and `select`, and the longer spellings other tools use).
 *
 * Resume files are COPIED into Vakanssi protected storage (never moved), so
 * the source install keeps working until the admin deactivates it.
 */
class WpJobOpeningsSource implements SourceInterface {

	/**
	 * Source key.
	 */
	const KEY = 'wpjo';

	/**
	 * Source job post type.
	 */
	const JOBS_POST_TYPE = 'awsm_job_openings';

	/**
	 * Source application post type.
	 */
	const APPLICATIONS_POST_TYPE = 'awsm_job_application';

	/**
	 * Known job-expiry meta keys, tried in order. WPJO stores the listing
	 * expiry under `awsm_job_expiry`; the other spellings are defensive.
	 *
	 * @var string[]
	 */
	const EXPIRY_META_KEYS = array( 'awsm_job_expiry', '_awsm_job_expiry', 'awsm_job_expiry_date', 'awsm_exp_list_on' );

	/**
	 * Candidate repository.
	 *
	 * @var CandidateRepository
	 */
	private $candidates;

	/**
	 * Application repository.
	 *
	 * @var ApplicationRepository
	 */
	private $applications;

	/**
	 * Application meta repository.
	 *
	 * @var ApplicationMetaRepository
	 */
	private $meta;

	/**
	 * CV file repository.
	 *
	 * @var FileRepository
	 */
	private $files;

	/**
	 * Protected file storage.
	 *
	 * @var ProtectedStorage
	 */
	private $storage;

	/**
	 * Pipeline stage service.
	 *
	 * @var StageService
	 */
	private $stages;

	/**
	 * Jobs in this batch whose location named no country we could resolve.
	 *
	 * @var int
	 */
	private $country_gaps = 0;

	/**
	 * Constructor (collaborators are injectable for tests).
	 *
	 * @param CandidateRepository|null       $candidates   Candidate repo.
	 * @param ApplicationRepository|null     $applications Application repo.
	 * @param ApplicationMetaRepository|null $meta         Application meta repo.
	 * @param FileRepository|null            $files        File repo.
	 * @param ProtectedStorage|null          $storage      Protected storage.
	 * @param StageService|null              $stages       Stage service.
	 */
	public function __construct(
		?CandidateRepository $candidates = null,
		?ApplicationRepository $applications = null,
		?ApplicationMetaRepository $meta = null,
		?FileRepository $files = null,
		?ProtectedStorage $storage = null,
		?StageService $stages = null
	) {
		$this->candidates   = $candidates ? $candidates : new CandidateRepository();
		$this->applications = $applications ? $applications : new ApplicationRepository();
		$this->meta         = $meta ? $meta : new ApplicationMetaRepository();
		$this->files        = $files ? $files : new FileRepository();
		$this->storage      = $storage ? $storage : new ProtectedStorage();
		$this->stages       = $stages ? $stages : new StageService();
	}

	/**
	 * {@inheritDoc}
	 */
	public function key() {
		return self::KEY;
	}

	/**
	 * `[awsmjobs]` is the listings shortcode; the block is what WP Job
	 * Openings puts on the `/job-openings/` page it creates for itself on
	 * activation — which, because `job-openings` is one of our candidate
	 * slugs, is exactly the page our wizard suggests first.
	 *
	 * @return string[]
	 */
	public function listing_markers() {
		return array( '[awsmjobs', 'wp:wp-job-openings' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * The plugin was renamed HireZoot in 2026 (its wp.org slug is still
	 * `wp-job-openings`), so the old name stays alongside the new one for
	 * owners who still know it by that name.
	 */
	public function label() {
		return __( 'HireZoot (formerly WP Job Openings)', 'vakanssi' );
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

	/**
	 * The uploads folder where WP Job Openings keeps the CV files applicants sent, read by
	 * the old-file cleanup ({@see \Vakanssi\Modules\Import\LegacyFiles}).
	 * Per site: wp_upload_dir() answers for the current site of a network.
	 *
	 * @return string[] Absolute folder paths.
	 */
	public function legacy_upload_dirs() {
		$uploads = wp_upload_dir( null, false );
		if ( empty( $uploads['basedir'] ) ) {
			return array();
		}

		return array( trailingslashit( (string) $uploads['basedir'] ) . 'awsm-job-openings' );
	}

	/*
	---------------------------------------------------------------------
	 * Jobs
	 * ------------------------------------------------------------------- */

	/**
	 * {@inheritDoc}
	 */
	public function import_job( \WP_Post $post, ImportLog $log ) {
		$args = array(
			'post_type'     => JobPostType::POST_TYPE,
			// Untrusted source content + admin unfiltered_html means
			// wp_insert_post won't kses it — sanitise here or a
			// <script> in the source body is stored XSS on the job page.
			// clean_source_html() first: kses alone leaves the script
			// INNER TEXT behind as stray prose.
			'post_title'    => sanitize_text_field( $post->post_title ),
			'post_content'  => wp_kses_post( AbstractSource::clean_source_html( $post->post_content ) ),
			'post_status'   => 'publish' === $post->post_status ? 'publish' : 'draft',
			'post_date'     => $post->post_date,
			'post_date_gmt' => $post->post_date_gmt,
		);

		/** This filter is documented in {@see \Vakanssi\Modules\Import\Sources\AbstractSource::create_job_from_source()}. */
		$filtered = apply_filters( 'vakanssi/import/row', $args, self::KEY, 'jobs' );
		if ( null === $filtered || false === $filtered ) {
			$log->add(
				sprintf(
					/* translators: %d: source job id. */
					__( 'Job %d skipped by a vakanssi/import/row callback.', 'vakanssi' ),
					(int) $post->ID
				)
			);
			$log->mark_skipped( 'jobs' );
			return 0;
		}
		$args = is_array( $filtered ) ? $filtered : $args;

		$new_id = wp_insert_post( wp_slash( $args ), true );

		if ( is_wp_error( $new_id ) || $new_id <= 0 ) {
			$message = is_wp_error( $new_id ) ? $new_id->get_error_message() : '';
			$log->add(
				sprintf(
					/* translators: 1: source job id, 2: error message. */
					__( 'Job %1$d failed to import: %2$s', 'vakanssi' ),
					(int) $post->ID,
					$message
				)
			);
			return 0;
		}

		$this->map_job_taxonomies( $post, (int) $new_id, $log );
		$this->map_job_expiry( $post, (int) $new_id, $log );

		return (int) $new_id;
	}

	/**
	 * Map the source job's terms across whatever taxonomies it carries.
	 *
	 * WPJO job specifications are user-defined taxonomies, so we classify each
	 * taxonomy by its NAME: `category`/`department` → Vakanssi departments,
	 * `location` → Vakanssi locations, `type` → employment-type job meta.
	 * Taxonomies of the source plugin are only visible while it is (or was in
	 * this request) registered; with the plugin deactivated the source post
	 * reports no taxonomies and the job imports without terms.
	 *
	 * @param \WP_Post  $post   Source job post.
	 * @param int       $new_id New Vakanssi job id.
	 * @param ImportLog $log   Import log.
	 * @return void
	 */
	private function map_job_taxonomies( \WP_Post $post, $new_id, ImportLog $log ) {
		$employment = array();

		// Build a taxonomy => term-names map. Active plugin: the term API
		// (unchanged — honours WPML/Polylang name filters). Deactivated: the
		// API can't see the unregistered taxonomies, so discover them and read
		// names from the term tables, keeping category/location/type instead
		// of silently dropping them.
		$term_sets  = array();
		$registered = get_object_taxonomies( $post );

		if ( array() !== $registered ) {
			foreach ( $registered as $taxonomy ) {
				$terms = wp_get_object_terms( $post->ID, $taxonomy );
				if ( is_wp_error( $terms ) ) {
					continue;
				}
				$term_sets[ $taxonomy ] = array_map(
					static function ( $term ) {
						return sanitize_text_field( $term->name );
					},
					$terms
				);
			}
		} else {
			foreach ( AbstractSource::discover_object_taxonomies( $post->ID ) as $taxonomy ) {
				$term_sets[ $taxonomy ] = AbstractSource::terms_by_relationship( $post->ID, $taxonomy );
			}
		}

		foreach ( $term_sets as $taxonomy => $names ) {
			if ( array() === $names ) {
				continue;
			}

			$haystack = strtolower( (string) $taxonomy );

			if ( false !== strpos( $haystack, 'category' ) || false !== strpos( $haystack, 'department' ) ) {
				$this->assign_terms( $new_id, $names, JobTaxonomies::DEPARTMENT, $log );
			} elseif ( false !== strpos( $haystack, 'location' ) ) {
				$this->assign_terms( $new_id, $names, JobTaxonomies::LOCATION, $log );
				// The single-job page and the JobPosting schema read the location
				// from the display-label meta (locality falls back to it) — a
				// term-only import left every job with no visible location and a
				// withheld Google-for-Jobs schema. The first name that could be
				// a term wins, slashed because update_post_meta() unslashes.
				$label = AbstractSource::first_usable_name( $names );
				if ( '' === (string) get_post_meta( $new_id, JobFields::META_DISPLAY_LABEL, true ) && '' !== $label ) {
					update_post_meta( $new_id, JobFields::META_DISPLAY_LABEL, wp_slash( $label ) );
				}
				$this->map_country( $new_id, $names, $log );
			} elseif ( false !== strpos( $haystack, 'type' ) ) {
				foreach ( $names as $name ) {
					$code = self::map_employment_type( $name );
					if ( null !== $code ) {
						$employment[ $code ] = true;
					} else {
						$log->add(
							sprintf(
								/* translators: 1: employment-type label, 2: source job id. */
								__( 'Unmapped employment type "%1$s" on job %2$d.', 'vakanssi' ),
								$name,
								(int) $post->ID
							)
						);
					}
				}
			} else {
				// A spec taxonomy whose name matches none of department/location/
				// type (e.g. "Salary", "Experience", "Industry", or a non-English
				// name) has no Vakanssi equivalent. Log it rather than dropping the
				// terms silently, so the operator can see what did not come across.
				$log->add(
					sprintf(
						/* translators: 1: source taxonomy name, 2: comma-separated term names, 3: source job id. */
						__( 'Job detail "%1$s" (%2$s) on job %3$d has no Vakanssi equivalent; not imported.', 'vakanssi' ),
						sanitize_text_field( (string) $taxonomy ),
						sanitize_text_field( implode( ', ', $names ) ),
						(int) $post->ID
					)
				);
			}
		}

		if ( array() !== $employment ) {
			update_post_meta( $new_id, JobFields::META_EMPLOYMENT, implode( ',', array_keys( $employment ) ) );
		}
	}

	/**
	 * Derive and store the job's country from its location terms.
	 *
	 * Mirrors {@see AbstractSource::map_country()} — this source predates that
	 * base class and stays standalone for stability.
	 *
	 * @param int       $new_id New Vakanssi job id.
	 * @param string[]  $names  Location term names.
	 * @param ImportLog $log    Import log.
	 * @return void
	 */
	private function map_country( $new_id, array $names, ImportLog $log ) {
		if ( '' !== LocationCountry::apply( $new_id, $names ) ) {
			return;
		}

		++$this->country_gaps;
		if ( 1 === $this->country_gaps ) {
			$log->add(
				__( 'Heads up: some imported jobs have a location that does not name a country, so no country code was set. Google for Jobs needs one; open each job and set the country (or, for remote jobs, the eligible countries).', 'vakanssi' )
			);
		}
	}

	/**
	 * Ensure terms exist in a Vakanssi taxonomy and assign them to the
	 * imported job, logging each name that cannot be a term (the shared
	 * AbstractSource::assign_term_names() rule).
	 *
	 * @param int       $new_id   New Vakanssi job id.
	 * @param string[]  $names    Term names.
	 * @param string    $taxonomy Target taxonomy.
	 * @param ImportLog $log      Import log.
	 * @return void
	 */
	private function assign_terms( $new_id, array $names, $taxonomy, ImportLog $log ) {
		foreach ( AbstractSource::assign_term_names( $new_id, $names, $taxonomy ) as $skipped ) {
			$log->add( AbstractSource::skipped_term_message( $taxonomy, $skipped ) );
		}
	}

	/**
	 * Copy the source job's expiry date (first parsable known meta key) into
	 * the Vakanssi `valid through` field.
	 *
	 * @param \WP_Post  $post   Source job post.
	 * @param int       $new_id New Vakanssi job id.
	 * @param ImportLog $log    Import log.
	 * @return void
	 */
	private function map_job_expiry( \WP_Post $post, $new_id, ImportLog $log ) {
		foreach ( self::EXPIRY_META_KEYS as $key ) {
			$raw = get_post_meta( $post->ID, $key, true );
			if ( '' === $raw || null === $raw || is_array( $raw ) ) {
				continue;
			}

			$timestamp = is_numeric( $raw ) ? (int) $raw : strtotime( (string) $raw );
			if ( false === $timestamp || $timestamp <= 0 ) {
				$log->add(
					sprintf(
						/* translators: 1: raw expiry value, 2: source job id. */
						__( 'Unparsable job expiry "%1$s" on job %2$d; skipped.', 'vakanssi' ),
						sanitize_text_field( (string) $raw ),
						(int) $post->ID
					)
				);
				continue;
			}

			update_post_meta( $new_id, JobFields::META_VALID_THROUGH, gmdate( 'Y-m-d', $timestamp ) );
			return;
		}
	}

	/*
	---------------------------------------------------------------------
	 * Applications
	 * ------------------------------------------------------------------- */

	/**
	 * {@inheritDoc}
	 */
	public function import_application( \WP_Post $post, $target_job_id, ImportLog $log ) {
		$target_job_id = (int) $target_job_id;

		$name = sanitize_text_field( (string) get_post_meta( $post->ID, 'awsm_applicant_name', true ) );
		if ( '' === $name ) {
			$name = sanitize_text_field( (string) $post->post_title );
		}
		$parts = preg_split( '/\s+/', trim( $name ) );
		$parts = is_array( $parts ) ? array_values( array_filter( $parts, 'strlen' ) ) : array();
		$first = array() !== $parts ? array_shift( $parts ) : '';
		$last  = implode( ' ', $parts );

		// Identity, so validated rather than sanitised: an address sanitisation
		// would rewrite must not decide which candidate this application joins.
		// See AbstractSource::importable_email().
		$raw_email = (string) get_post_meta( $post->ID, 'awsm_applicant_email', true );
		$email     = AbstractSource::importable_email( $raw_email, $post, $log );
		$phone     = sanitize_text_field( (string) get_post_meta( $post->ID, 'awsm_applicant_phone', true ) );
		// Left out (and logged) when longer than the column holds.
		$phone = AbstractSource::importable_phone( $phone, $post, $log );

		// Dedupe by email: report a merge before upsert decides for us.
		if ( '' !== $email ) {
			$identity = EmailIdentity::normalize( $email );
			if ( '' !== $identity ) {
				$existing = $this->candidates->find_by_identity( $identity );
				if ( $existing ) {
					$log->add(
						sprintf(
							/* translators: %d: source application id. */
							__( 'Candidate merged with an existing record (source application %d).', 'vakanssi' ),
							(int) $post->ID
						)
					);
					// A later application must not degrade a fuller stored name
					// ("Ada Lovelace" -> "Ada L."); see AbstractSource.
					$kept  = AbstractSource::preserve_fuller_name(
						array(
							'first' => $first,
							'last'  => $last,
						),
						$existing
					);
					$first = $kept['first'];
					$last  = $kept['last'];
				}
			}
		}

		$candidate_id = $this->candidates->upsert_by_identity(
			array(
				'email'      => $email,
				'first_name' => $first,
				'last_name'  => $last,
				'phone'      => $phone,
				'source'     => 'imported',
			)
		);

		if ( $candidate_id <= 0 ) {
			$log->add(
				sprintf(
					/* translators: %d: source application id. */
					__( 'Application %d failed: could not save the candidate.', 'vakanssi' ),
					(int) $post->ID
				)
			);
			return 0;
		}

		// Map the source post status onto the target job's pipeline.
		$stage_rows = $this->stages->for_job( $target_job_id );
		$mapped     = self::map_status_to_stage( (string) $post->post_status, $stage_rows );
		if ( ! $mapped['matched'] ) {
			$log->add(
				sprintf(
					/* translators: 1: source application status, 2: source application id. */
					__( 'Unmapped status "%1$s" on application %2$d; placed in the first stage.', 'vakanssi' ),
					sanitize_key( (string) $post->post_status ),
					(int) $post->ID
				)
			);
		}

		$created_at  = $this->source_created_at( $post );
		$application = array(
			'job_id'       => $target_job_id,
			'job_title'    => (string) get_the_title( $target_job_id ),
			'candidate_id' => (int) $candidate_id,
			'stage_id'     => (int) $mapped['stage_id'],
			'status'       => $this->stages->status_for_type( (string) $mapped['type'] ),
			'source'       => self::KEY,
			'payload'      => wp_json_encode(
				array_merge(
					array(
						'imported_from' => self::KEY,
						'source_id'     => (int) $post->ID,
					),
					// An address we refused as identity is still the only way to
					// reach this person: keep it on the application (staff-only)
					// so a recruiter can correct it, rather than losing it.
					AbstractSource::unusable_email_payload( $raw_email, $email )
				)
			),
		);
		if ( '' !== $created_at ) {
			$application['created_at'] = $created_at;
		}
		// Imported PII falls under the retention policy (no-consent window,
		// measured from the original submission date) so the anonymisation
		// cron reaches it — a NULL retention_until would exempt it forever.
		$application['retention_until'] = AbstractSource::retention_until_from( $created_at );

		/** This filter is documented in {@see \Vakanssi\Modules\Import\Sources\AbstractSource::create_job_from_source()}. */
		$filtered = apply_filters( 'vakanssi/import/row', $application, self::KEY, 'applications' );
		if ( null === $filtered || false === $filtered ) {
			$log->add(
				sprintf(
					/* translators: %d: source application id. */
					__( 'Application %d skipped by a vakanssi/import/row callback.', 'vakanssi' ),
					(int) $post->ID
				)
			);
			$log->mark_skipped( 'applications' );
			return 0;
		}
		$application = is_array( $filtered ) ? $filtered : $application;

		$application_id = (int) $this->applications->insert( $application );

		if ( $application_id <= 0 ) {
			$log->add(
				sprintf(
					/* translators: %d: source application id. */
					__( 'Application %d failed: could not save the application.', 'vakanssi' ),
					(int) $post->ID
				)
			);
			return 0;
		}

		$letter = (string) get_post_meta( $post->ID, 'awsm_applicant_letter', true );
		if ( '' === $letter ) {
			$letter = (string) get_post_meta( $post->ID, 'awsm_cover_letter', true );
		}
		if ( '' !== $letter ) {
			$this->meta->add( $application_id, 'cover_letter', sanitize_textarea_field( $letter ) );
		}

		$this->import_resume( $post, $application_id, (int) $candidate_id, $log );

		return $application_id;
	}

	/**
	 * Copy the application's resume attachment (if any) into protected storage
	 * and record the CV pointer row. A missing file logs and continues — it is
	 * never fatal to the application import.
	 *
	 * @param \WP_Post  $post           Source application post.
	 * @param int       $application_id New application id.
	 * @param int       $candidate_id   Candidate id.
	 * @param ImportLog $log            Import log.
	 * @return void
	 */
	private function import_resume( \WP_Post $post, $application_id, $candidate_id, ImportLog $log ) {
		$attachment_id = (int) get_post_meta( $post->ID, 'awsm_attachment_id', true );

		if ( $attachment_id <= 0 ) {
			// Defensive fallback: some WPJO versions attach the upload as a child
			// of the application post instead of referencing it in meta.
			$children = get_children(
				array(
					'post_parent' => $post->ID,
					'post_type'   => 'attachment',
					'numberposts' => 1,
					'orderby'     => 'ID',
					'order'       => 'ASC',
				)
			);
			$child    = array() !== $children ? array_shift( $children ) : null;
			if ( $child instanceof \WP_Post ) {
				$attachment_id = (int) $child->ID;
			}
		}

		if ( $attachment_id <= 0 ) {
			$log->add(
				sprintf(
					/* translators: %d: source application id. */
					__( 'Application %d has no resume attachment.', 'vakanssi' ),
					(int) $post->ID
				)
			);
			return;
		}

		$file = get_attached_file( $attachment_id );
		if ( ! $file || ! file_exists( $file ) ) {
			$log->add(
				sprintf(
					/* translators: %d: source application id. */
					__( 'Skipped: missing resume file for application %d.', 'vakanssi' ),
					(int) $post->ID
				)
			);
			return;
		}

		$reason = '';
		$stored = $this->copy_into_storage( $file, $reason );
		if ( null === $stored ) {
			$log->add( AbstractSource::copy_refused_message( $reason, (int) $post->ID ) );
			return;
		}

		// WP Job Openings stores uploads under a hashed on-disk name and keeps the
		// candidate-facing filename in the attachment's `awsm_actual_file_name`
		// meta. Prefer that human name for display so staff see "Jane-Doe-CV.pdf"
		// instead of an opaque hash; keep the verified extension from storage.
		$human = sanitize_file_name( (string) get_post_meta( $attachment_id, 'awsm_actual_file_name', true ) );
		if ( '' !== $human ) {
			$ext                = pathinfo( (string) $stored['filename'], PATHINFO_EXTENSION );
			$human_ext          = pathinfo( $human, PATHINFO_EXTENSION );
			$stored['filename'] = ( '' !== $ext && strtolower( $human_ext ) !== strtolower( $ext ) )
				? pathinfo( $human, PATHINFO_FILENAME ) . '.' . $ext
				: $human;
		}

		$file_id = $this->files->insert(
			array(
				'application_id' => (int) $application_id,
				'candidate_id'   => (int) $candidate_id,
				'path'           => $stored['path'],
				'filename'       => $stored['filename'],
				'mime'           => $stored['mime'],
				'size'           => $stored['size'],
				'hash'           => $stored['hash'],
			)
		);

		if ( ! $file_id ) {
			// A failed pointer row must not leave orphaned bytes behind.
			$this->storage->delete_stored( $stored['path'] );
			$log->add(
				sprintf(
					/* translators: %d: source application id. */
					__( 'Skipped: could not record the resume file for application %d.', 'vakanssi' ),
					(int) $post->ID
				)
			);
		}
	}

	/**
	 * Copy a local file into protected storage under a randomised name, the
	 * same shape {@see ProtectedStorage::store_upload()} produces — so the
	 * pipeline UI serves imported resumes exactly like native CV uploads.
	 * (`store_upload()` itself cannot be reused: it requires a genuine PHP
	 * upload via `is_uploaded_file()`.)
	 *
	 * @param string      $file   Absolute path to the source file.
	 * @param string|null $reason Set to why it was refused, else ''.
	 * @return array<string, mixed>|null Stored metadata, or null on failure.
	 */
	private function copy_into_storage( $file, &$reason = null ) {
		// Shared implementation — same whitelist, size cap, magic-byte check,
		// and orphan cleanup as every other source (see AbstractSource).
		return AbstractSource::copy_verified_into_storage( $this->storage, $file, $reason );
	}

	/**
	 * The application's original submission time (GMT mysql datetime), or ''
	 * when the source post carries no usable date.
	 *
	 * @param \WP_Post $post Source application post.
	 * @return string
	 */
	private function source_created_at( \WP_Post $post ) {
		return AbstractSource::original_created_at( $post );
	}

	/**
	 * See {@see AbstractSource::applications_past_retention()}. WPJO links an
	 * application to its job by post_parent only.
	 *
	 * @param int $after_id Import cursor.
	 * @return int
	 */
	public function applications_past_retention( $after_id = 0 ) {
		return AbstractSource::count_past_import_retention( $this->applications_post_type(), $this->jobs_post_type(), array(), $after_id );
	}

	/*
	---------------------------------------------------------------------
	 * Pure mapping helpers (unit-tested; no WordPress calls)
	 * ------------------------------------------------------------------- */

	/**
	 * Map a source employment-type label to a Vakanssi/schema.org code.
	 *
	 * Labels are normalised (lowercased, punctuation removed) so "Full Time",
	 * "Full-time", and "full_time" all resolve to FULL_TIME. Unknown labels
	 * return null so the caller can log them.
	 *
	 * @param string $label Source term label (e.g. "Full Time").
	 * @return string|null Employment-type code, or null when unmapped.
	 */
	public static function map_employment_type( $label ) {
		$normalized = strtolower( (string) preg_replace( '/[^a-zA-Z]/', '', (string) $label ) );
		if ( '' === $normalized ) {
			return null;
		}

		$map = array(
			'fulltime'   => 'FULL_TIME',
			'parttime'   => 'PART_TIME',
			'contract'   => 'CONTRACTOR',
			'contractor' => 'CONTRACTOR',
			'freelance'  => 'CONTRACTOR',
			'temporary'  => 'TEMPORARY',
			'temp'       => 'TEMPORARY',
			'internship' => 'INTERN',
			'intern'     => 'INTERN',
			'volunteer'  => 'VOLUNTEER',
			'perdiem'    => 'PER_DIEM',
			'other'      => 'OTHER',
		);

		return isset( $map[ $normalized ] ) ? $map[ $normalized ] : null;
	}

	/**
	 * Map a raw WPJO application post status onto a pipeline stage.
	 *
	 * `$stages` are stage rows (`id`, `name`, `slug`, `type`) ordered by
	 * position — the shape {@see StageService::for_job()} returns. Statuses are
	 * matched semantically:
	 *  - `publish`/`new`/`pending`      → the first stage;
	 *  - `in-progress`                  → a screening-ish OPEN stage (name/slug
	 *                                     containing screen/review/progress/phone);
	 *  - `shortlisted`                  → a shortlist-ish stage (shortlist, else
	 *                                     interview);
	 *  - `rejected`                     → the first LOST-type stage;
	 *  - `select` (WP Job Openings' own key), `selected`/`hired` → the first WON-type stage.
	 *
	 * Anything unmatched falls back to the first stage with `matched` false so
	 * the caller can log it. Pure: safe to call without WordPress loaded.
	 *
	 * @param string                           $post_status Raw source post status.
	 * @param array<int, array<string, mixed>> $stages      Stage rows, ordered by position.
	 * @return array{stage_id: int, type: string, matched: bool}
	 */
	public static function map_status_to_stage( $post_status, array $stages ) {
		$stages = array_values( $stages );
		$first  = isset( $stages[0] ) ? $stages[0] : null;
		$result = array(
			'stage_id' => $first ? (int) $first['id'] : 0,
			'type'     => $first && isset( $first['type'] ) ? (string) $first['type'] : 'open',
			'matched'  => false,
		);

		if ( null === $first ) {
			return $result;
		}

		$status = strtolower( str_replace( array( '-', '_', ' ' ), '', (string) $post_status ) );

		if ( '' === $status || in_array( $status, array( 'publish', 'new', 'pending' ), true ) ) {
			$result['matched'] = true;
			return $result;
		}

		if ( in_array( $status, array( 'inprogress', 'progress' ), true ) ) {
			return self::stage_by_keywords( $stages, array( 'screen', 'review', 'progress', 'phone' ), $result );
		}

		if ( in_array( $status, array( 'shortlisted', 'shortlist' ), true ) ) {
			return self::stage_by_keywords( $stages, array( 'shortlist', 'interview' ), $result );
		}

		if ( in_array( $status, array( 'rejected', 'reject', 'declined' ), true ) ) {
			return self::stage_by_type( $stages, 'lost', $result );
		}

		if ( in_array( $status, array( 'select', 'selected', 'hired' ), true ) ) {
			return self::stage_by_type( $stages, 'won', $result );
		}

		return $result;
	}

	/**
	 * Find the first OPEN stage whose name/slug contains one of the keywords,
	 * trying each keyword in priority order across all stages.
	 *
	 * @param array<int, array<string, mixed>> $stages   Stage rows.
	 * @param string[]                         $keywords Keywords, highest priority first.
	 * @param array<string, mixed>             $fallback First-stage fallback result.
	 * @return array{stage_id: int, type: string, matched: bool}
	 */
	private static function stage_by_keywords( array $stages, array $keywords, array $fallback ) {
		foreach ( $keywords as $keyword ) {
			foreach ( $stages as $stage ) {
				$type = isset( $stage['type'] ) ? (string) $stage['type'] : '';
				if ( 'open' !== $type ) {
					continue;
				}
				$haystack = strtolower( ( isset( $stage['name'] ) ? (string) $stage['name'] : '' ) . ' ' . ( isset( $stage['slug'] ) ? (string) $stage['slug'] : '' ) );
				if ( false !== strpos( $haystack, $keyword ) ) {
					return array(
						'stage_id' => (int) $stage['id'],
						'type'     => $type,
						'matched'  => true,
					);
				}
			}
		}

		return $fallback;
	}

	/**
	 * Find the first stage of a lifecycle type (`won`/`lost`).
	 *
	 * @param array<int, array<string, mixed>> $stages   Stage rows.
	 * @param string                           $type     Stage type to find.
	 * @param array<string, mixed>             $fallback First-stage fallback result.
	 * @return array{stage_id: int, type: string, matched: bool}
	 */
	private static function stage_by_type( array $stages, $type, array $fallback ) {
		foreach ( $stages as $stage ) {
			if ( isset( $stage['type'] ) && (string) $stage['type'] === $type ) {
				return array(
					'stage_id' => (int) $stage['id'],
					'type'     => $type,
					'matched'  => true,
				);
			}
		}

		return $fallback;
	}
}
