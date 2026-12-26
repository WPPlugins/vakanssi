<?php
/**
 * Shared machinery for competitor-import sources.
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
use Vakanssi\Modules\Intake\CaptureService;
use Vakanssi\Modules\Jobs\JobFields;
use Vakanssi\Modules\Jobs\JobPostType;
use Vakanssi\Modules\Jobs\JobTaxonomies;
use Vakanssi\Modules\Jobs\TermNames;
use Vakanssi\Modules\Pipeline\StageService;
use Vakanssi\Security\ProtectedStorage;
use Vakanssi\Support\EmailIdentity;
use Vakanssi\Support\EmailInput;
use Vakanssi\Support\PlainText;
use Vakanssi\Support\Svg;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Base class for competitor-import sources: owns the shared collaborators
 * (repositories, protected storage, pipeline stages) and the record plumbing
 * every source repeats — creating the target job post, candidate upsert with
 * email dedupe, application-row insertion, protected-storage CV copying, and
 * semantic stage matching.
 *
 * The behaviour deliberately mirrors {@see WpJobOpeningsSource} (the first
 * shipped source, kept standalone for stability): same defensive meta
 * handling, same log lines, same copy-never-move file semantics. Per-plugin
 * knowledge — post types, meta keys, statuses — stays in the concrete
 * sources.
 */
abstract class AbstractSource implements SourceInterface {

	/**
	 * Markers that mean "this page content already renders THIS plugin's job
	 * list" — its listing shortcode(s) and block(s).
	 *
	 * Declared here, next to everything else we know about the source, because
	 * two unrelated places need the same answer: the onboarding wizard ranks a
	 * page higher when it looks like an existing careers page, and then decides
	 * whether to append our own embed to it. Those two used to disagree — the
	 * ranker knew `[jobs]`, the appender did not — so the wizard recommended
	 * the page that already had a rival's board and then stacked a second one
	 * underneath it on the site's live careers URL.
	 *
	 * Matching rules (see {@see \Vakanssi\Modules\Import\SourceRegistry::listing_source_label()}):
	 *  - a marker starting with `[` is a shortcode opener, matched only when
	 *    followed by a space, `]`, or `/`, so `[jobs` never matches `[jobsearch]`;
	 *  - anything else is matched as a literal substring, for block comments
	 *    like `wp:wp-job-openings/blocks`.
	 *
	 * Defaults to none so a source that does not render a listing (or a
	 * third-party source predating this method) keeps working.
	 *
	 * @return string[]
	 */
	public function listing_markers() {
		return array();
	}

	/**
	 * Candidate repository.
	 *
	 * @var CandidateRepository
	 */
	protected $candidates;

	/**
	 * Application repository.
	 *
	 * @var ApplicationRepository
	 */
	protected $applications;

	/**
	 * Application meta repository.
	 *
	 * @var ApplicationMetaRepository
	 */
	protected $meta;

	/**
	 * CV file repository.
	 *
	 * @var FileRepository
	 */
	protected $files;

	/**
	 * Protected file storage.
	 *
	 * @var ProtectedStorage
	 */
	protected $storage;

	/**
	 * Pipeline stage service.
	 *
	 * @var StageService
	 */
	protected $stages;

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

	/*
	---------------------------------------------------------------------
	 * Jobs
	 * ------------------------------------------------------------------- */

	/**
	 * Remove <script>/<style> ELEMENTS — tags AND contents — from untrusted
	 * source HTML before kses. wp_kses_post() strips the tags but leaves the
	 * inner text behind, so an imported description used to end with stray
	 * code prose ('alert("x")'). An unclosed element swallows to the end of
	 * the string rather than leaking its code as text. Then repair what is
	 * malformed: from WordPress 7.2, wp_kses_post() drops all the text after
	 * an icon that is not closed properly. Pure.
	 *
	 * @param string $html Raw source HTML.
	 * @return string
	 */
	public static function clean_source_html( $html ) {
		return Svg::repair_markup( (string) preg_replace( '#<(script|style)\b[^>]*>.*?(</\1\s*>|$)#is', '', (string) $html ) );
	}

	/**
	 * Create the target `vakanssi_job` post from a source job post, preserving
	 * title, content, and the original publish date. A failure is logged and
	 * reported as 0 — mapping details are the caller's job.
	 *
	 * @param \WP_Post  $post        Source job post.
	 * @param string    $post_status Target post status (`publish` or `draft`).
	 * @param ImportLog $log         Import log.
	 * @return int New Vakanssi job id, or 0 on failure.
	 */
	protected function create_job_from_source( \WP_Post $post, $post_status, ImportLog $log ) {
		$args = array(
			'post_type'     => JobPostType::POST_TYPE,
			// Source content is untrusted (a front-end job submitter or
			// a malicious prior plugin controls it). The import runs as
			// an admin who holds unfiltered_html, so wp_insert_post
			// would NOT kses it — sanitise explicitly, or a <script> in
			// a source listing body becomes stored XSS on the public
			// job page. clean_source_html() first: kses alone leaves
			// the script INNER TEXT behind as stray prose.
			'post_title'    => sanitize_text_field( $post->post_title ),
			'post_content'  => wp_kses_post( self::clean_source_html( $post->post_content ) ),
			'post_status'   => 'publish' === $post_status ? 'publish' : 'draft',
			'post_date'     => $post->post_date,
			'post_date_gmt' => $post->post_date_gmt,
		);

		/**
		 * Filters a mapped row immediately before a competitor import inserts it.
		 *
		 * Applies once per row across every import source
		 * ({@see WpJobManagerSource}, {@see SimpleJobBoardSource} via this
		 * shared base class, and standalone {@see \Vakanssi\Modules\Import\Sources\WpJobOpeningsSource}'s
		 * own mirrored call sites) — for `jobs`, `$row` is the `wp_insert_post()`
		 * args array; for `applications`, it is the application row array
		 * {@see \Vakanssi\Database\Repositories\ApplicationRepository::insert()}
		 * receives.
		 *
		 * Returning `null` or `false` SKIPS the row entirely (nothing is
		 * inserted) and counts it in the run's `jobs_skipped`/`apps_skipped`
		 * tally (see {@see \Vakanssi\Modules\Import\ImportRunner::run_batch()}'s
		 * returned summary). Any other non-array return is ignored (the
		 * original row is used unchanged) rather than risking a fatal on
		 * insert.
		 *
		 * This runs AFTER the built-in kses/sanitize step, so a callback owns
		 * sanitizing any value it adds or changes: the returned `jobs` row
		 * reaches `wp_insert_post()` unfiltered again, and an `applications`
		 * callback can also alter retention fields (e.g. `retention_until`),
		 * which are likewise trusted as-is from here on.
		 *
		 * @since 0.32.0
		 *
		 * @param array<string, mixed> $row        The mapped row about to be inserted.
		 * @param string               $source_key Import source key (e.g. `wpjo`).
		 * @param string               $type       `jobs` or `applications`.
		 */
		$filtered = apply_filters( 'vakanssi/import/row', $args, $this->key(), 'jobs' );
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

		return (int) $new_id;
	}

	/**
	 * Derive and store the job's country code from its free-text location.
	 *
	 * Google for Jobs withholds the ENTIRE JobPosting schema without a country,
	 * and no import source used to set one — so every imported job was
	 * ineligible and the import reported plain success. The resolver is
	 * conservative (see {@see LocationCountry}); when it cannot tell, this logs
	 * one summary line per batch rather than guessing a country.
	 *
	 * @param int       $new_id New Vakanssi job id.
	 * @param string[]  $texts  Candidate location texts, best first.
	 * @param ImportLog $log    Import log.
	 * @return string The stored country code, or ''.
	 */
	protected function map_country( $new_id, array $texts, ImportLog $log ) {
		$code = LocationCountry::apply( $new_id, $texts );
		if ( '' !== $code ) {
			return $code;
		}

		++$this->country_gaps;
		if ( 1 === $this->country_gaps ) {
			$log->add(
				__( 'Heads up: some imported jobs have a location that does not name a country, so no country code was set. Google for Jobs needs one; open each job and set the country (or, for remote jobs, the eligible countries).', 'vakanssi' )
			);
		}

		return '';
	}

	/**
	 * Ensure terms exist in a Vakanssi taxonomy and assign them to the
	 * imported job, logging each name that cannot be a term.
	 *
	 * @param int            $new_id   New Vakanssi job id.
	 * @param string[]       $names    Term names.
	 * @param string         $taxonomy Target taxonomy.
	 * @param ImportLog|null $log      Import log for skipped names.
	 * @return void
	 */
	protected function assign_terms( $new_id, array $names, $taxonomy, $log = null ) {
		foreach ( self::assign_term_names( $new_id, $names, $taxonomy ) as $skipped ) {
			if ( $log instanceof ImportLog ) {
				$log->add( self::skipped_term_message( $taxonomy, $skipped ) );
			}
		}
	}

	/**
	 * Find or create each named term (TermNames: slug-based reuse, the same
	 * rule as the job editor's Location picker) and add them to the job.
	 *
	 * Term ids are resolved explicitly, never passed as names, so a numeric
	 * term name is not mistaken for a term id by `wp_set_object_terms()`. A
	 * name with nothing visible or an empty slug ("???", an em dash) is
	 * skipped: looked up as is, it matched the first term in the taxonomy.
	 *
	 * Shared by every importer, the CSV one included.
	 *
	 * @param int      $new_id   Job id.
	 * @param string[] $names    Term names, unslashed (plain or HTML-encoded).
	 * @param string   $taxonomy Target taxonomy.
	 * @return string[] The non-empty names that were skipped.
	 */
	public static function assign_term_names( $new_id, array $names, $taxonomy ) {
		$ids     = array();
		$skipped = array();

		foreach ( $names as $name ) {
			$name = trim( (string) $name );
			if ( '' === $name ) {
				continue;
			}
			if ( '' === TermNames::usable( $name ) ) {
				$skipped[] = $name;
				continue;
			}

			$term_id = TermNames::find_or_create( $name, $taxonomy );
			if ( $term_id > 0 ) {
				$ids[] = $term_id;
			}
		}

		if ( array() !== $ids ) {
			wp_set_object_terms( (int) $new_id, $ids, $taxonomy, true );
		}

		return $skipped;
	}

	/**
	 * The import-log line for a department or location name that was skipped.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $name     The name as the source had it.
	 * @return string
	 */
	public static function skipped_term_message( $taxonomy, $name ) {
		$name = PlainText::from_html( $name );

		return JobTaxonomies::LOCATION === $taxonomy
			/* translators: %s: a location name from the imported data. */
			? sprintf( __( 'The location "%s" was skipped: it has no letters or numbers.', 'vakanssi' ), $name )
			/* translators: %s: a department name from the imported data. */
			: sprintf( __( 'The department "%s" was skipped: it has no letters or numbers.', 'vakanssi' ), $name );
	}

	/**
	 * The first name in a list that can be a term, or ''.
	 *
	 * @param string[] $names Term names.
	 * @return string
	 */
	public static function first_usable_name( array $names ) {
		foreach ( $names as $name ) {
			if ( '' !== TermNames::usable( $name ) ) {
				return (string) $name;
			}
		}

		return '';
	}

	/**
	 * The sanitised term names a source post carries in one taxonomy.
	 *
	 * When the source plugin is deactivated its taxonomy is no longer
	 * registered, so the WordPress term API refuses to return the terms — yet
	 * the term relationships still exist in the database. Rather than drop the
	 * category/location/type silently, this falls back to reading them
	 * straight from the term tables, so an import preserves them whether or
	 * not the source plugin is still active.
	 *
	 * @param int    $post_id  Source post id.
	 * @param string $taxonomy Source taxonomy.
	 * @return string[]
	 */
	protected function source_term_names( $post_id, $taxonomy ) {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return self::terms_by_relationship( (int) $post_id, $taxonomy );
		}

		$terms = wp_get_object_terms( (int) $post_id, $taxonomy );
		if ( is_wp_error( $terms ) ) {
			return array();
		}

		$names = array();
		foreach ( $terms as $term ) {
			$names[] = sanitize_text_field( $term->name );
		}

		return $names;
	}

	/**
	 * Term names for an object in a taxonomy read directly from the term
	 * tables — the fallback for an unregistered (deactivated-plugin) taxonomy
	 * that the term API can't see. Read-only; source data is never touched.
	 *
	 * @param int    $post_id  Source post id.
	 * @param string $taxonomy Source taxonomy name.
	 * @return string[]
	 */
	public static function terms_by_relationship( $post_id, $taxonomy ) {
		global $wpdb;

		$names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an unregistered taxonomy is invisible to the term API; bounded read of one object's terms.
			$wpdb->prepare(
				'SELECT t.name FROM %i t
				 INNER JOIN %i tt ON tt.term_id = t.term_id
				 INNER JOIN %i tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
				 WHERE tr.object_id = %d AND tt.taxonomy = %s',
				array( $wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_relationships, (int) $post_id, $taxonomy )
			)
		);

		return array_map( 'sanitize_text_field', (array) $names );
	}

	/**
	 * WordPress core taxonomies, excluded from deactivated-plugin discovery so
	 * a source job that was also filed under a core `category` doesn't get
	 * that category mis-mapped into a Vakanssi department. We only want the
	 * source plugin's OWN taxonomies back.
	 *
	 * @var string[]
	 */
	private const CORE_TAXONOMIES = array( 'category', 'post_tag', 'nav_menu', 'link_category', 'post_format', 'wp_theme', 'wp_template_part_area', 'wp_pattern_category' );

	/**
	 * The taxonomy names an object carries, read directly from the term tables
	 * (excluding core taxonomies). A source whose taxonomies it discovers
	 * dynamically (rather than from fixed constants) needs this when the source
	 * plugin is deactivated — get_object_taxonomies() only knows registered
	 * taxonomies. Behaviour for an active plugin is unchanged; callers use the
	 * term API on the active path and only fall back to this when discovery
	 * returns nothing.
	 *
	 * @param int $post_id Source post id.
	 * @return string[]
	 */
	public static function discover_object_taxonomies( $post_id ) {
		global $wpdb;

		$taxonomies = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- unregistered taxonomies are invisible to get_object_taxonomies; placeholders built from a fixed constant; bounded read of one object.
			$wpdb->prepare(
				'SELECT DISTINCT tt.taxonomy FROM %i tt
				 INNER JOIN %i tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
				 WHERE tr.object_id = %d AND tt.taxonomy NOT IN ( ' . implode( ',', array_fill( 0, count( self::CORE_TAXONOMIES ), '%s' ) ) . ' )',
				array_merge( array( $wpdb->term_taxonomy, $wpdb->term_relationships, (int) $post_id ), self::CORE_TAXONOMIES )
			)
		);

		return array_map( 'strval', (array) $taxonomies );
	}

	/**
	 * Map source employment-type term labels (shared WPJO label vocabulary)
	 * onto the Vakanssi employment-types job meta, logging unmapped labels.
	 *
	 * @param int       $new_id        New Vakanssi job id.
	 * @param string[]  $names         Source employment-type labels.
	 * @param int       $source_job_id Source job id (for the log line).
	 * @param ImportLog $log           Import log.
	 * @return void
	 */
	protected function assign_employment_types( $new_id, array $names, $source_job_id, ImportLog $log ) {
		$employment = array();

		foreach ( $names as $name ) {
			$code = WpJobOpeningsSource::map_employment_type( $name );
			if ( null !== $code ) {
				$employment[ $code ] = true;
			} else {
				$log->add(
					sprintf(
						/* translators: 1: employment-type label, 2: source job id. */
						__( 'Unmapped employment type "%1$s" on job %2$d.', 'vakanssi' ),
						$name,
						(int) $source_job_id
					)
				);
			}
		}

		if ( array() !== $employment ) {
			update_post_meta( $new_id, JobFields::META_EMPLOYMENT, implode( ',', array_keys( $employment ) ) );
		}
	}

	/*
	---------------------------------------------------------------------
	 * Candidates & applications
	 * ------------------------------------------------------------------- */

	/**
	 * An imported address, but only if it survives sanitisation unchanged.
	 *
	 * The email is the candidate's IDENTITY here: it decides which existing
	 * record an imported application merges into. `sanitize_email()` is a
	 * filter, not a validator — it strips what it cannot represent and hands
	 * back something `is_email()` approves. Importing `dána@example.test`
	 * therefore produced `dna@example.test`, and if a different, real person
	 * already existed at that address the two were silently merged: one
	 * person's applications, notes, files, exports and erasure requests
	 * attached to another's record, and mail addressed to a mailbox the
	 * applicant never gave us.
	 *
	 * So an address sanitisation would rewrite is not used as identity at all.
	 * The application is still imported, under a candidate with no email, which
	 * keeps that person DISTINCT (the unique index exempts NULL identities)
	 * rather than folding them into someone else. The log says which source
	 * application needs attention without repeating the address in plaintext —
	 * import logs are deliberately PII-free — and the raw value is preserved on
	 * the application payload by the callers that carry source fields.
	 *
	 * @param mixed     $raw  Untrusted address from the source record.
	 * @param \WP_Post  $post Source application post (for the log line).
	 * @param ImportLog $log  Import log.
	 * @return string The address, or '' when it cannot be trusted as identity.
	 */
	public static function importable_email( $raw, \WP_Post $post, ImportLog $log ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return '';
		}

		$clean = EmailInput::validated( $raw );
		if ( null !== $clean ) {
			return $clean;
		}

		$log->add(
			sprintf(
				/* translators: %d: source application id. */
				__( 'Application %d had an email address this site cannot store (it would have to be altered to be saved). The application was imported without it, so it will not be merged with another candidate; the original value is kept on the application for you to correct.', 'vakanssi' ),
				(int) $post->ID
			)
		);

		return '';
	}

	/**
	 * An imported phone number, or '' when it is longer than the column holds.
	 *
	 * `candidates.phone` is varchar(64) and is never cut (see
	 * {@see CandidateRepository::REFUSED_LENGTHS}). A longer one used to fail
	 * the candidate's write, and with it the whole application. Like an
	 * address that cannot be stored, it is left out and the row is imported;
	 * the log names the source application, not the number, as import logs
	 * are kept free of personal data.
	 *
	 * @param mixed     $raw  Untrusted phone number from the source record.
	 * @param \WP_Post  $post Source application post (for the log line).
	 * @param ImportLog $log  Import log.
	 * @return string The phone number (see CaptureService::imported_phone()), or ''.
	 */
	public static function importable_phone( $raw, \WP_Post $post, ImportLog $log ) {
		$phone = sanitize_text_field( (string) $raw );
		if ( null === CandidateRepository::too_long( array( 'phone' => $phone ) ) ) {
			// Normalised as the apply form stores a number, when it meets the
			// form's phone rule; kept as the source stored it otherwise.
			return CaptureService::imported_phone( $phone );
		}

		$log->add(
			sprintf(
				/* translators: 1: source application id, 2: the most characters a phone number can have, e.g. 64. */
				__( 'Application %1$d had a phone number longer than %2$d characters. It was imported without it.', 'vakanssi' ),
				(int) $post->ID,
				CandidateRepository::REFUSED_LENGTHS['phone']
			)
		);

		return '';
	}

	/**
	 * The payload fragment recording an address we refused as identity.
	 *
	 * Refusing to merge on a mutated address must not mean throwing the address
	 * away: it is still the only way to reach that applicant. It goes on the
	 * application payload, which is staff-only and already carries source
	 * fields, so a recruiter can read it and correct the record. Empty when the
	 * address was fine (or absent), so ordinary imports gain nothing.
	 *
	 * @param string $raw    Address as the source stored it.
	 * @param string $usable Address accepted as identity, '' when refused.
	 * @return array<string, string>
	 */
	public static function unusable_email_payload( $raw, $usable ) {
		$raw = trim( (string) $raw );

		if ( '' === $raw || '' !== (string) $usable ) {
			return array();
		}

		return array( 'unimportable_email' => sanitize_text_field( $raw ) );
	}

	/**
	 * Upsert the candidate for a source application, deduplicating by email —
	 * a merge is reported before the upsert decides for us. A failure is
	 * logged and reported as 0.
	 *
	 * @param string    $name  Candidate full name.
	 * @param string    $email Candidate email.
	 * @param string    $phone Candidate phone.
	 * @param \WP_Post  $post  Source application post (for the log line).
	 * @param ImportLog $log   Import log.
	 * @return int Candidate id, or 0 on failure.
	 */
	protected function upsert_candidate( $name, $email, $phone, \WP_Post $post, ImportLog $log ) {
		$email = self::importable_email( $email, $post, $log );
		$split = self::split_name( sanitize_text_field( (string) $name ) );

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
					// Two applications from the same person often carry
					// different name spellings ("Ada Lovelace" then "Ada L.").
					// The later row used to win unconditionally, degrading the
					// record to the sparser name. Keep whichever is more
					// complete instead.
					$split = self::preserve_fuller_name( $split, $existing );
				}
			}
		}

		$candidate_id = $this->candidates->upsert_by_identity(
			array(
				'email'      => $email,
				'first_name' => $split['first'],
				'last_name'  => $split['last'],
				'phone'      => self::importable_phone( $phone, $post, $log ),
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

		return (int) $candidate_id;
	}

	/**
	 * Insert the application row for a source application in its mapped stage.
	 * The stored payload always records the import provenance
	 * (`imported_from`, `source_id`); `$payload_extra` merges on top. A
	 * failure is logged and reported as 0.
	 *
	 * @param \WP_Post             $post          Source application post.
	 * @param int                  $target_job_id The imported Vakanssi job id.
	 * @param int                  $candidate_id  Candidate id.
	 * @param array<string, mixed> $mapped        Stage mapping (`stage_id`, `type`).
	 * @param array<string, mixed> $payload_extra Extra payload entries.
	 * @param ImportLog            $log           Import log.
	 * @return int Application id, or 0 on failure.
	 */
	protected function insert_application_row( \WP_Post $post, $target_job_id, $candidate_id, array $mapped, array $payload_extra, ImportLog $log ) {
		$target_job_id = (int) $target_job_id;
		$created_at    = $this->source_created_at( $post );
		$application   = array(
			'job_id'       => $target_job_id,
			'job_title'    => (string) get_the_title( $target_job_id ),
			'candidate_id' => (int) $candidate_id,
			'stage_id'     => (int) $mapped['stage_id'],
			'status'       => $this->stages->status_for_type( (string) $mapped['type'] ),
			'source'       => $this->key(),
			'payload'      => wp_json_encode(
				array_merge(
					array(
						'imported_from' => $this->key(),
						'source_id'     => (int) $post->ID,
					),
					$payload_extra
				)
			),
		);
		if ( '' !== $created_at ) {
			$application['created_at'] = $created_at;
		}
		// Imported PII must fall under the retention policy like native
		// applications, or the auto-anonymisation cron (which skips NULL
		// retention_until) would keep competitor CVs forever. The deadline is
		// measured from the ORIGINAL submission date — importing must not reset
		// the clock and unlawfully extend how long the data is kept.
		$application['retention_until'] = $this->import_retention_until( $created_at );

		/** This filter is documented in {@see create_job_from_source()}. */
		$filtered = apply_filters( 'vakanssi/import/row', $application, $this->key(), 'applications' );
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

		return $application_id;
	}

	/*
	---------------------------------------------------------------------
	 * Resume files
	 * ------------------------------------------------------------------- */

	/**
	 * Copy a media-library attachment into protected storage and record the
	 * CV pointer row. A missing file logs and continues — never fatal.
	 *
	 * @param int       $attachment_id    Attachment post id.
	 * @param int       $application_id   New application id.
	 * @param int       $candidate_id     Candidate id.
	 * @param int       $source_id        Source application id (for log lines).
	 * @param ImportLog $log              Import log.
	 * @param string    $display_filename Optional human filename override.
	 * @return bool Whether a file row was recorded.
	 */
	protected function import_attachment_file( $attachment_id, $application_id, $candidate_id, $source_id, ImportLog $log, $display_filename = '' ) {
		$file = get_attached_file( (int) $attachment_id );

		return $this->import_local_file( $file ? $file : '', $application_id, $candidate_id, $source_id, $log, $display_filename );
	}

	/**
	 * Copy a local file into protected storage (never moved — the source
	 * install keeps working) and record the CV pointer row. Every failure
	 * mode logs and continues.
	 *
	 * @param string    $file             Absolute path to the source file.
	 * @param int       $application_id   New application id.
	 * @param int       $candidate_id     Candidate id.
	 * @param int       $source_id        Source application id (for log lines).
	 * @param ImportLog $log              Import log.
	 * @param string    $display_filename Optional human filename override — for
	 *                                    sources whose ON-DISK name is mangled
	 *                                    bookkeeping (e.g. Simple Job Board's
	 *                                    "{id}_{hash}-name.pdf"). The verified
	 *                                    extension from storage always wins,
	 *                                    mirroring the WPJO actual-name handling.
	 * @return bool Whether a file row was recorded.
	 */
	protected function import_local_file( $file, $application_id, $candidate_id, $source_id, ImportLog $log, $display_filename = '' ) {
		if ( '' === (string) $file || ! file_exists( $file ) ) {
			$log->add(
				sprintf(
					/* translators: %d: source application id. */
					__( 'Skipped: missing resume file for application %d.', 'vakanssi' ),
					(int) $source_id
				)
			);
			return false;
		}

		$reason = '';
		$stored = $this->copy_into_storage( $file, $reason );
		if ( null === $stored ) {
			$log->add( self::copy_refused_message( $reason, (int) $source_id ) );
			return false;
		}

		$display = sanitize_file_name( (string) $display_filename );
		if ( '' !== $display ) {
			$ext                = pathinfo( (string) $stored['filename'], PATHINFO_EXTENSION );
			$display_ext        = pathinfo( $display, PATHINFO_EXTENSION );
			$stored['filename'] = ( '' !== $ext && strtolower( $display_ext ) !== strtolower( $ext ) )
				? pathinfo( $display, PATHINFO_FILENAME ) . '.' . $ext
				: $display;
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
					(int) $source_id
				)
			);
			return false;
		}

		return true;
	}

	/**
	 * Copy a local file into protected storage under a randomised name, the
	 * same shape {@see ProtectedStorage::store_upload()} produces — so the
	 * pipeline UI serves imported resumes exactly like native CV uploads.
	 * (`store_upload()` itself cannot be reused: it requires a genuine PHP
	 * upload via `is_uploaded_file()`.)
	 *
	 * @param string      $file   Absolute path to the source file.
	 * @param string|null $reason Set to why it was refused ('content' when the
	 *                            bytes are no accepted CV type), else ''.
	 * @return array<string, mixed>|null Stored metadata, or null on failure.
	 */
	protected function copy_into_storage( $file, &$reason = null ) {
		return self::copy_verified_into_storage( $this->storage, $file, $reason );
	}

	/**
	 * The import-log line for a resume that could not be copied.
	 *
	 * Says why when the reason is known, so an import that drops CVs tells
	 * the person running it which files and why, instead of only "could not
	 * copy".
	 *
	 * @param string $reason    Reason from copy_verified_into_storage().
	 * @param int    $source_id Source application id.
	 * @return string
	 */
	public static function copy_refused_message( $reason, $source_id ) {
		if ( 'content' === $reason ) {
			return sprintf(
				/* translators: %d: source application id. */
				__( 'Skipped: the resume file for application %d was not imported because its content is not a PDF or Word document.', 'vakanssi' ),
				(int) $source_id
			);
		}

		return sprintf(
			/* translators: %d: source application id. */
			__( 'Skipped: could not copy the resume file for application %d.', 'vakanssi' ),
			(int) $source_id
		);
	}

	/**
	 * Verify a source file, then copy it into protected storage under a
	 * randomised name — the single shared implementation both AbstractSource
	 * subclasses and the standalone WpJobOpeningsSource use, so the security
	 * checks (whitelist, size cap, magic-byte content check) can never drift
	 * between two copies. Returns the same shape store_upload() produces.
	 * (store_upload() itself can't be reused: it requires a genuine PHP upload
	 * via is_uploaded_file().)
	 *
	 * @param ProtectedStorage $storage Protected storage.
	 * @param string           $file    Absolute path to the source file.
	 * @param string|null      $reason  Set to why the file was refused
	 *                                  ('content' when its bytes are no
	 *                                  accepted CV type), else ''.
	 * @return array<string, mixed>|null Stored metadata, or null on failure.
	 */
	public static function copy_verified_into_storage( ProtectedStorage $storage, $file, &$reason = null ) {
		$reason = '';
		$storage->ensure();

		// A relative VAKANSSI_STORAGE_DIR would be created in the working directory.
		$dir = $storage->base_dir();
		if ( ! $storage->has_valid_location() || ! wp_mkdir_p( $dir ) ) {
			return null;
		}

		$verified = self::verify_cv_file( $storage, $file, $reason );
		if ( null === $verified ) {
			return null;
		}

		$stored = bin2hex( random_bytes( 16 ) ) . '.' . $verified['ext'];
		$dest   = trailingslashit( $dir ) . $stored;

		if ( ! copy( $file, $dest ) ) {
			// Clean up any partial bytes a failed copy left behind.
			if ( file_exists( $dest ) ) {
				wp_delete_file( $dest );
			}
			return null;
		}

		// Owner read/write only, mirroring store_upload(); on hosts that reject
		// 0600, fall back to stripping group/other from the directory's own mode.
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- restricting permissions on a freshly-created private file.
		if ( ! chmod( $dest, 0600 ) ) {
			chmod( $dest, fileperms( $dir ) & 0600 );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_chmod

		return array(
			'path'     => $stored,
			'filename' => $verified['filename'],
			'mime'     => $verified['mime'],
			'size'     => (int) filesize( $dest ),
			'hash'     => (string) hash_file( 'sha256', $dest ),
		);
	}

	/**
	 * Validate a source file before it is copied into protected storage,
	 * mirroring the apply-path defences store_upload() enforces: a size cap,
	 * an extension whitelist, and a magic-byte content check so a file whose
	 * bytes don't match its claimed document type is refused (not just trusted
	 * by extension). Returns the sanitised filename, verified extension, and
	 * real mime, or null to reject.
	 *
	 * @param ProtectedStorage $storage Protected storage (owns the signature check).
	 * @param string           $file    Absolute source path.
	 * @param string|null      $reason  Set to 'content' when the bytes are no
	 *                                  accepted CV type.
	 * @return array{filename: string, ext: string, mime: string}|null
	 */
	private static function verify_cv_file( ProtectedStorage $storage, $file, &$reason = null ) {
		// safe_filename(), not sanitize_file_name(): a rival plugin's uploads are
		// untrusted input too, and the stored display name must not carry a bidi
		// override that spoofs its extension in the recruiter UI.
		$filename = ProtectedStorage::safe_filename( basename( $file ) );
		$ext      = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );

		if ( ! in_array( $ext, self::allowed_cv_extensions(), true ) ) {
			return null;
		}

		// wp_filesize() answers 0 for a file that is not there (it checks
		// file_exists() first), which is rejected below.
		$size = (int) wp_filesize( $file );
		$max  = self::max_cv_bytes();
		if ( $size <= 0 || ( $max > 0 && $size > $max ) ) {
			return null;
		}

		// Signature check, the same one the apply form runs: a .pdf, .doc or
		// .docx must start with that format's bytes. The core check below
		// rejects only on a non-empty proper_filename, which core sets only
		// when it renames an image; for an HTML page named cv.pdf it answers
		// ext and type false instead, so that file passed and was stored as
		// application/pdf. Extensions without a signature
		// (rtf, odt, txt, or any added through the filter below) defer to
		// core's verdict, as on the apply path.
		//
		// A file whose bytes are a different type the apply form accepts (a
		// .docx saved with a .doc name) is kept under the type it really is:
		// an import runs once, and refusing it would lose a real CV. Bytes that
		// match none of those types (an HTML page named .pdf, a PDF with junk
		// before its header, which the apply form refuses too) are refused.
		if ( ! $storage->content_matches_ext( $file, $ext ) ) {
			$actual = '';
			foreach ( array_keys( ProtectedStorage::CV_MIME_MAP ) as $candidate ) {
				if ( $candidate !== $ext && in_array( $candidate, self::allowed_cv_extensions(), true ) && $storage->content_matches_ext( $file, $candidate ) ) {
					$actual = $candidate;
					break;
				}
			}
			if ( '' === $actual ) {
				$reason = 'content';
				return null;
			}
			$filename = pathinfo( $filename, PATHINFO_FILENAME ) . '.' . $actual;
			$ext      = $actual;
		}

		// Content check for the rest: a file whose real bytes are a DIFFERENT
		// known type than its extension claims is refused. This fails OPEN on
		// an indeterminate result: where finfo is unavailable
		// wp_check_filetype_and_ext can't confirm the type, and dropping a
		// legitimate candidate CV would be worse than the low-severity spoof
		// this guards against.
		$mime    = '';
		$allowed = array();
		foreach ( self::allowed_cv_extensions() as $allowed_ext ) {
			$type = wp_check_filetype( 'x.' . $allowed_ext );
			if ( ! empty( $type['type'] ) ) {
				$allowed[ $allowed_ext ] = $type['type'];
				if ( $allowed_ext === $ext ) {
					$mime = (string) $type['type'];
				}
			}
		}
		$check = wp_check_filetype_and_ext( $file, $filename, $allowed );
		// A non-empty proper_filename means WP detected the content is really a
		// different type and rewrote the name — a definite mismatch: reject.
		if ( ! empty( $check['proper_filename'] ) ) {
			return null;
		}
		if ( ! empty( $check['type'] ) ) {
			$mime = (string) $check['type'];
		}

		return array(
			'filename' => $filename,
			'ext'      => $ext,
			'mime'     => '' !== $mime ? $mime : 'application/octet-stream',
		);
	}

	/**
	 * The largest CV file an import copies, in bytes (0 = no limit).
	 *
	 * @return int
	 */
	public static function max_cv_bytes() {
		return (int) apply_filters( 'vakanssi/storage/max_upload_size', wp_max_upload_size() );
	}

	/**
	 * Resolve a loosely-typed file reference to a local file path ('' when it
	 * cannot be resolved). Handles the shapes source plugins store: an
	 * attachment id, an upload array (`file`/`path`/`url` keys or a plain
	 * list), a URL inside the uploads dir, or an absolute path.
	 *
	 * An attachment (by id, or a URL WordPress maps to one) is used only when
	 * it is filed under the application being imported: these values come
	 * from fields the applicant typed, so another applicant's attachment id
	 * would otherwise copy that person's CV onto this application.
	 *
	 * @param mixed          $value     Raw meta value.
	 * @param int            $source_id Source application post id (0: no
	 *                                  attachment is accepted).
	 * @param ImportLog|null $log       Where a refused attachment is logged.
	 * @return string
	 */
	protected function resolve_file_reference( $value, $source_id = 0, ?ImportLog $log = null ) {
		if ( is_array( $value ) ) {
			foreach ( array( 'file', 'path', 'url' ) as $key ) {
				if ( isset( $value[ $key ] ) && is_scalar( $value[ $key ] ) ) {
					$file = $this->resolve_file_reference( $value[ $key ], $source_id, $log );
					if ( '' !== $file ) {
						return $file;
					}
				}
			}
			foreach ( $value as $item ) {
				if ( is_scalar( $item ) ) {
					$file = $this->resolve_file_reference( $item, $source_id, $log );
					if ( '' !== $file ) {
						return $file;
					}
				}
			}
			return '';
		}

		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}

		if ( is_numeric( $value ) && ! $this->owns_attachment( (int) $value, $source_id, $log ) ) {
			return '';
		}
		if ( is_numeric( $value ) ) {
			$file = get_attached_file( (int) $value );
			return $file && file_exists( $file ) ? $file : '';
		}

		if ( preg_match( '#^https?://#i', $value ) ) {
			$attachment_id = attachment_url_to_postid( $value );
			if ( $attachment_id > 0 && ! $this->owns_attachment( $attachment_id, $source_id, $log ) ) {
				return '';
			}
			if ( $attachment_id > 0 ) {
				$file = get_attached_file( $attachment_id );
				if ( $file && file_exists( $file ) ) {
					return $file;
				}
			}

			// Fall back to mapping an uploads URL onto the uploads dir. The
			// URL-derived path is confined the same way as a raw path — a
			// crafted ".../uploads/../../secret.pdf" URL still resolves out of
			// the tree otherwise, and only the extension whitelist would stand
			// between it and exfiltration.
			$uploads = wp_upload_dir();
			$baseurl = (string) $uploads['baseurl'];
			if ( '' !== $baseurl && 0 === strpos( $value, $baseurl ) ) {
				$mapped = trailingslashit( $uploads['basedir'] ) . ltrim( substr( $value, strlen( $baseurl ) ), '/' );
				return $this->unless_foreign( $this->confine_to_uploads( $mapped ), $source_id, $log );
			}
			return '';
		}

		// Raw paths come from SOURCE meta the plugin never wrote — applicant-
		// defined form fields can put anything here.
		return $this->unless_foreign( $this->confine_to_uploads( $value ), $source_id, $log );
	}

	/**
	 * A resolved uploads file, or '' when it is another record's attachment.
	 * A URL spelled differently (a doubled slash) or a plain path reaches the
	 * same file without attachment_url_to_postid() matching, so the file is
	 * looked up by the path WordPress stores for an attachment.
	 *
	 * @param string         $real      Confined real path, or ''.
	 * @param int            $source_id Source application post id.
	 * @param ImportLog|null $log       Import log.
	 * @return string
	 */
	private function unless_foreign( $real, $source_id, ?ImportLog $log ) {
		$root = realpath( (string) wp_upload_dir()['basedir'] );
		if ( '' === $real || false === $root ) {
			return $real;
		}
		$ids = get_posts(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'any',
				'fields'      => 'ids',
				'numberposts' => 1,
				'meta_key'    => '_wp_attached_file', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one exact lookup per resume reference during an import.
				'meta_value'  => ltrim( substr( $real, strlen( $root ) ), '/' ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
			)
		);

		return $ids && ! $this->owns_attachment( (int) $ids[0], $source_id, $log ) ? '' : $real;
	}

	/**
	 * Whether an attachment is filed under the source application (its
	 * post_parent); logs the refusal when it is not.
	 *
	 * @param int            $attachment_id Attachment post id.
	 * @param int            $source_id     Source application post id.
	 * @param ImportLog|null $log           Import log.
	 * @return bool
	 */
	private function owns_attachment( $attachment_id, $source_id, ?ImportLog $log ) {
		if ( (int) $source_id > 0 && (int) wp_get_post_parent_id( $attachment_id ) === (int) $source_id ) {
			return true;
		}
		// A number that is not an attachment was never a file: nothing to log.
		if ( $log && 'attachment' === get_post_type( $attachment_id ) ) {
			/* translators: 1: attachment id, 2: source application id. */
			$log->add( sprintf( __( 'Skipped attachment %1$d for application %2$d: it belongs to a different record.', 'vakanssi' ), (int) $attachment_id, (int) $source_id ) );
		}

		return false;
	}

	/**
	 * Resolve a path and return it only if it lives inside the uploads tree
	 * ('' otherwise). realpath() collapses `..` and symlinks, so a traversal
	 * or a symlink pointing outside uploads is rejected; the trailing slash on
	 * the root blocks sibling-prefix tricks (`/uploads-evil`). This is the one
	 * gate for every file reference an import copies into protected storage —
	 * without it an import could exfiltrate wp-config.php or other tenants'
	 * files through the authenticated CV endpoint.
	 *
	 * @param string $path Candidate absolute path.
	 * @return string Confined real path, or ''.
	 */
	private function confine_to_uploads( $path ) {
		$real = realpath( $path );
		if ( false === $real ) {
			return '';
		}

		$uploads_root = realpath( (string) wp_upload_dir()['basedir'] );
		if ( false === $uploads_root || 0 !== strpos( $real, trailingslashit( $uploads_root ) ) ) {
			return '';
		}

		return $real;
	}

	/**
	 * Document extensions an import may copy into protected storage — the
	 * same family the apply-path upload whitelist accepts.
	 *
	 * @return string[]
	 */
	public static function allowed_cv_extensions() {
		/**
		 * Filters the file extensions the importer will copy as CVs.
		 *
		 * @param string[] $extensions Lower-case extensions, no dots.
		 */
		return (array) apply_filters(
			'vakanssi/import/allowed_cv_extensions',
			array( 'pdf', 'doc', 'docx', 'rtf', 'odt', 'txt' )
		);
	}

	/**
	 * Retention deadline (GMT mysql datetime) for an imported application,
	 * measured from its original submission date so importing never extends
	 * the lawful storage window. Imported records carry no consent, so the
	 * conservative no-consent window is used (same filter as the apply path).
	 *
	 * @param string $created_at Original submission GMT datetime, or ''.
	 * @return string
	 */
	protected function import_retention_until( $created_at ) {
		return self::retention_until_from( $created_at );
	}

	/**
	 * The window, in months, an imported application is kept for: the
	 * no-consent setting through the same `vakanssi/retention/months` filter
	 * the apply path uses, never under one month. The one copy both the
	 * importer and the Import screen's warning read, so they cannot disagree.
	 *
	 * @return int
	 */
	public static function import_retention_months() {
		$months = (int) apply_filters( 'vakanssi/retention/months', (int) vakanssi_setting( 'retention_months_no_consent', 6 ), false );

		return max( 1, $months );
	}

	/**
	 * Static form of {@see import_retention_until()}, for sources that do not
	 * extend this class.
	 *
	 * @param string $created_at Original submission GMT datetime, or ''.
	 * @return string
	 */
	public static function retention_until_from( $created_at ) {
		$months = self::import_retention_months();

		$base = '' !== $created_at ? strtotime( $created_at . ' UTC' ) : time();
		if ( false === $base ) {
			$base = time();
		}

		return gmdate( 'Y-m-d H:i:s', strtotime( "+{$months} months", $base ) );
	}

	/**
	 * The application's original submission time (GMT mysql datetime), or ''
	 * when the source post carries no usable date.
	 *
	 * @param \WP_Post $post Source application post.
	 * @return string
	 */
	protected function source_created_at( \WP_Post $post ) {
		return self::original_created_at( $post );
	}

	/**
	 * Static form of {@see source_created_at()}, for sources that do not
	 * extend this class.
	 *
	 * @param \WP_Post $post Source application post.
	 * @return string
	 */
	public static function original_created_at( \WP_Post $post ) {
		$gmt = (string) $post->post_date_gmt;
		if ( '' !== $gmt && '0000-00-00 00:00:00' !== $gmt ) {
			return $gmt;
		}

		$local = (string) $post->post_date;
		if ( '' !== $local && '0000-00-00 00:00:00' !== $local ) {
			return get_gmt_from_date( $local );
		}

		return '';
	}

	/**
	 * How many of this source's not-yet-imported applications the daily purge
	 * would anonymize right after the import. 0 here: only a bundled source
	 * whose import_application() applies retention_until_from() to
	 * original_created_at() overrides it (a subclass may store its own dates).
	 *
	 * @param int $after_id Only count ids after this import cursor.
	 * @return int
	 */
	public function applications_past_retention( $after_id = 0 ) {
		unset( $after_id );
		return 0;
	}

	/**
	 * Count source applications the importer would import (ids after the
	 * cursor, as post_ids_after() walks them, linked to an importable source
	 * job by the ImportRunner rule) whose original date is older than
	 * import_retention_months(). One COUNT, no rows loaded into PHP.
	 *
	 * The job rule: post_parent when set, else (only for sources with link
	 * meta) the link-meta value cast to an integer. The count can differ from
	 * the import in these cases. It counts too many when a job fails to
	 * import, when an earlier link-meta key holds a number that is not a job,
	 * when a key holds a non-numeric value before a job id (PHP reads only the
	 * first value per key), when a value like "12abc" casts to a job id, when
	 * a key differs only in case, and during a "Run again" (the cursor
	 * restarts at 0 and already-imported applications count). It counts too
	 * few when a source job was imported by an earlier run or batch and then
	 * trashed, deleted or otherwise made non-importable in the source plugin
	 * (the importer finds the imported copy; the SQL checks the source job),
	 * and when a link-meta value is a number to PHP but not to CAST, such as
	 * "1e2" or one with a leading newline.
	 * The cutoff is taken at render time, while the purge runs later, so an
	 * application whose deadline falls in between is not counted; at a month
	 * end the cutoff can count one whose deadline is up to three days away
	 * (PHP rolls "Aug 31 + 6 months" over to March 3). Plain comparisons and
	 * CAST keep it portable to the SQLite integration.
	 *
	 * @param string   $post_type      Source application post type ('' = none).
	 * @param string   $jobs_post_type Source job post type.
	 * @param string[] $link_meta_keys Job-link meta keys used when post_parent is 0.
	 * @param int      $after_id       Import cursor.
	 * @return int
	 */
	public static function count_past_import_retention( $post_type, $jobs_post_type, array $link_meta_keys = array(), $after_id = 0 ) {
		global $wpdb;

		if ( '' === (string) $post_type || '' === (string) $jobs_post_type ) {
			return 0;
		}

		$months = self::import_retention_months();
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( "-{$months} months", time() ) );
		$zero   = '0000-00-00 00:00:00';
		$jobs   = (string) $jobs_post_type;
		// The link-meta branch is switched off by its flag when a source has
		// no link meta; the IN list then holds one unused placeholder.
		$keys = array() !== $link_meta_keys ? array_values( array_map( 'strval', $link_meta_keys ) ) : array( '' );
		$args = array_merge(
			array( $wpdb->posts, (string) $post_type, max( 0, (int) $after_id ), $zero, $cutoff, $zero, $zero, get_date_from_gmt( $cutoff ), $wpdb->posts, $jobs, array() !== $link_meta_keys ? 1 : 0, $wpdb->postmeta, $wpdb->posts ),
			$keys,
			array( $jobs )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one read-only COUNT over wp_posts; unregistered source types and statuses are invisible to WP_Query, and the warning must reflect the rows as they are now.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i a WHERE a.post_type = %s AND a.post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) AND a.ID > %d"
				. ' AND ( ( a.post_date_gmt <> %s AND a.post_date_gmt < %s ) OR ( a.post_date_gmt = %s AND a.post_date <> %s AND a.post_date < %s ) )'
				. " AND ( ( a.post_parent > 0 AND EXISTS ( SELECT 1 FROM %i j WHERE j.ID = a.post_parent AND j.post_type = %s AND j.post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) ) )"
				. ' OR ( %d = 1 AND a.post_parent = 0 AND EXISTS ( SELECT 1 FROM %i m INNER JOIN %i j ON j.ID = CAST( m.meta_value AS UNSIGNED ) WHERE m.post_id = a.ID AND m.meta_key IN ( ' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . " ) AND j.post_type = %s AND j.post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) ) ) )",
				$args
			)
		);
	}

	/*
	---------------------------------------------------------------------
	 * Pure helpers (no WordPress calls)
	 * ------------------------------------------------------------------- */

	/**
	 * Split a full name into first/last on whitespace.
	 *
	 * @param string $name Full name.
	 * @return array{first: string, last: string}
	 */
	protected static function split_name( $name ) {
		$parts = preg_split( '/\s+/', trim( (string) $name ) );
		$parts = is_array( $parts ) ? array_values( array_filter( $parts, 'strlen' ) ) : array();
		$first = array() !== $parts ? array_shift( $parts ) : '';

		return array(
			'first' => $first,
			'last'  => implode( ' ', $parts ),
		);
	}

	/**
	 * Blank out incoming name parts that would replace a fuller stored name.
	 *
	 * `CandidateRepository::upsert_by_identity()` never blanks a stored value,
	 * so emptying a part here means "keep what is already stored". Since
	 * 1.3.17 it also never replaces one (it fills only empty fields), so a
	 * stored name always stays: a later "Ada L." still loses to a stored
	 * "Ada Lovelace", and a fuller later spelling no longer replaces a
	 * shorter stored one. This check is now a second guard for that rule.
	 *
	 * @param array{first: string, last: string} $split    Incoming split name.
	 * @param array<string, mixed>               $existing Stored candidate row.
	 * @return array{first: string, last: string}
	 */
	public static function preserve_fuller_name( array $split, array $existing ) {
		$map = array(
			'first' => 'first_name',
			'last'  => 'last_name',
		);

		foreach ( $map as $key => $column ) {
			$stored   = isset( $existing[ $column ] ) ? trim( (string) $existing[ $column ] ) : '';
			$incoming = trim( (string) $split[ $key ] );

			if ( '' === $stored || '' === $incoming ) {
				continue;
			}

			if ( self::text_length( $incoming ) <= self::text_length( $stored ) ) {
				$split[ $key ] = '';
			}
		}

		return $split;
	}

	/**
	 * Multibyte-safe string length (names are not always ASCII).
	 *
	 * @param string $value Value.
	 * @return int
	 */
	private static function text_length( $value ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value );
	}

	/**
	 * The first-stage fallback stage-mapping result for a stage list.
	 *
	 * `$stages` are stage rows (`id`, `name`, `slug`, `type`) ordered by
	 * position — the shape {@see StageService::for_job()} returns.
	 *
	 * @param array<int, array<string, mixed>> $stages Stage rows, ordered by position.
	 * @return array{stage_id: int, type: string, matched: bool}
	 */
	protected static function first_stage_result( array $stages ) {
		$stages = array_values( $stages );
		$first  = isset( $stages[0] ) ? $stages[0] : null;

		return array(
			'stage_id' => $first ? (int) $first['id'] : 0,
			'type'     => $first && isset( $first['type'] ) ? (string) $first['type'] : 'open',
			'matched'  => false,
		);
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
	/**
	 * Map a source plugin's application status onto a target pipeline stage.
	 *
	 * The vocabulary (`new`, `in-process`, `shortlisted`, `rejected`,
	 * `selected`) is shared by more than one source plugin, and the semantics
	 * are the same everywhere: an outcome must survive the migration. Dropping
	 * every application into the first stage turns a rejected candidate back
	 * into a live one and erases a hire, which is worse than a missing import —
	 * the recruiter cannot see that anything was lost.
	 *
	 * Anything unrecognised falls back to the first stage with `matched` false,
	 * so the caller logs it rather than silently inventing an outcome. Pure.
	 *
	 * @param string                           $status Raw source status.
	 * @param array<int, array<string, mixed>> $stages Stage rows, ordered by position.
	 * @return array{stage_id: int, type: string, matched: bool}
	 */
	protected static function map_application_status( $status, array $stages ) {
		$result = self::first_stage_result( $stages );
		if ( 0 === $result['stage_id'] ) {
			return $result;
		}

		$status = strtolower( str_replace( array( '-', '_', ' ' ), '', (string) $status ) );

		if ( '' === $status || in_array( $status, array( 'new', 'pending', 'publish' ), true ) ) {
			$result['matched'] = true;
			return $result;
		}

		if ( in_array( $status, array( 'inprocess', 'inprogress', 'progress' ), true ) ) {
			return self::stage_by_keywords( $stages, array( 'screen', 'review', 'progress', 'phone' ), $result );
		}

		if ( in_array( $status, array( 'shortlisted', 'shortlist' ), true ) ) {
			return self::stage_by_keywords( $stages, array( 'shortlist', 'interview' ), $result );
		}

		if ( in_array( $status, array( 'rejected', 'reject', 'declined' ), true ) ) {
			return self::stage_by_type( $stages, 'lost', $result );
		}

		if ( in_array( $status, array( 'selected', 'hired' ), true ) ) {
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
	protected static function stage_by_keywords( array $stages, array $keywords, array $fallback ) {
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
	protected static function stage_by_type( array $stages, $type, array $fallback ) {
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
