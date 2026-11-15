<?php
/**
 * Simple Job Board import source.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Sources;

use Vakanssi\Modules\Import\ImportLog;
use Vakanssi\Modules\Jobs\JobFields;
use Vakanssi\Modules\Jobs\JobTaxonomies;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Imports jobs and applications from the "Simple Job Board" plugin.
 *
 * Source model (read-only, works with the plugin deactivated):
 *  - jobs are `jobpost` posts with fixed taxonomies (`jobpost_category`,
 *    `jobpost_location`, `jobpost_job_type`);
 *  - applications are `jobpost_applicants` posts linked to the job via
 *    `post_parent`, with the submitted form fields stored as individual post
 *    metas. The application form is user-defined, so the meta KEYS vary per
 *    site — applicant data is therefore classified heuristically (see
 *    {@see classify_applicant_meta()}) and every unrecognised field is
 *    preserved verbatim rather than dropped;
 *  - free Simple Job Board tracks no application progress, so every imported
 *    application lands in the first pipeline stage.
 *
 * Resume files are COPIED into Vakanssi protected storage (never moved), so
 * the source install keeps working until the admin deactivates it.
 */
class SimpleJobBoardSource extends AbstractSource {

	/**
	 * Source key.
	 */
	const KEY = 'sjb';

	/**
	 * Source job post type.
	 */
	const JOBS_POST_TYPE = 'jobpost';

	/**
	 * Source application post type.
	 */
	const APPLICATIONS_POST_TYPE = 'jobpost_applicants';

	/**
	 * Source job taxonomies (fixed names in Simple Job Board).
	 */
	const TAX_CATEGORY = 'jobpost_category';
	const TAX_LOCATION = 'jobpost_location';
	const TAX_TYPE     = 'jobpost_job_type';

	/**
	 * Meta keys tried (in order) to link an application to its job when
	 * `post_parent` is 0. Simple Job Board itself links via `post_parent`;
	 * these spellings are defensive.
	 *
	 * @var string[]
	 */
	const JOB_LINK_META_KEYS = array( 'job_id', '_job_id', 'jobpost_id', 'sjb_job_id', 'parent_job_id' );

	/**
	 * Applicant-field key prefixes removed when deriving a human label.
	 * Simple Job Board prefixes user-defined form fields with `jobapp_`.
	 *
	 * @var string[]
	 */
	const FIELD_KEY_PREFIXES = array( 'jobapp_', 'sjb_' );

	/**
	 * Simple Job Board's application-status meta key. Written on every
	 * submission and edited from the applicant screen's status meta box.
	 *
	 * @var string
	 */
	const STATUS_META = 'sjb_jobapp_status';

	/**
	 * Field keys that name the APPLICANT's address, best first. Matched after
	 * Simple Job Board's `jobapp_` / `sjb_` prefix is removed, so both the
	 * plugin's own `jobapp_email` and a hand-rolled `email` land here.
	 *
	 * @var string[]
	 */
	const EMAIL_KEYS = array( 'email', 'applicant_email', 'candidate_email', 'your_email', 'email_address' );

	/**
	 * Field keys that name the APPLICANT, best first.
	 *
	 * @var string[]
	 */
	const NAME_KEYS = array( 'name', 'full_name', 'applicant_name', 'candidate_name', 'your_name' );

	/**
	 * Key fragments that mark a field as somebody OTHER than the applicant.
	 *
	 * A referral, a current employer, an emergency contact and a hiring manager
	 * are all real fields on real application forms, and every one of them holds
	 * a third party's name or address. Importing one as the candidate is worse
	 * than importing nothing: it silently mails, exports and erases the wrong
	 * person. Fields matching these are never chosen as identity, however early
	 * they appear.
	 *
	 * @var string[]
	 */
	const THIRD_PARTY_KEYS = array( 'referr', 'referee', 'refere', 'company', 'employer', 'organisation', 'organization', 'recruiter', 'manager', 'supervisor', 'emergency', 'contact_person', 'next_of_kin', 'parent', 'guardian', 'reference' );

	/**
	 * {@inheritDoc}
	 */
	public function key() {
		return self::KEY;
	}

	/**
	 * `[jobpost]` is Simple Job Board's listings shortcode.
	 *
	 * @return string[]
	 */
	public function listing_markers() {
		return array( '[jobpost' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'Simple Job Board', 'vakanssi' );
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
	 * The uploads folder where Simple Job Board keeps the CV files applicants sent, read by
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

		return array( trailingslashit( (string) $uploads['basedir'] ) . 'jobpost' );
	}

	/*
	---------------------------------------------------------------------
	 * Jobs
	 * ------------------------------------------------------------------- */

	/**
	 * {@inheritDoc}
	 */
	public function import_job( \WP_Post $post, ImportLog $log ) {
		$new_id = $this->create_job_from_source( $post, $post->post_status, $log );
		if ( $new_id <= 0 ) {
			return 0;
		}

		$this->assign_terms( $new_id, $this->source_term_names( $post->ID, self::TAX_CATEGORY ), JobTaxonomies::DEPARTMENT, $log );
		$locations = $this->source_term_names( $post->ID, self::TAX_LOCATION );
		$this->assign_terms( $new_id, $locations, JobTaxonomies::LOCATION, $log );
		// The single-job page and the JobPosting schema read the location from
		// the display-label meta (locality falls back to it) — a term-only
		// import left the job with no visible location. The first name that
		// could be a term wins; update_post_meta() unslashes, so it is slashed.
		$label = self::first_usable_name( $locations );
		if ( '' !== $label ) {
			update_post_meta( $new_id, JobFields::META_DISPLAY_LABEL, wp_slash( $label ) );
		}
		$this->map_country( $new_id, $locations, $log );
		$this->assign_employment_types( $new_id, $this->source_term_names( $post->ID, self::TAX_TYPE ), (int) $post->ID, $log );

		return $new_id;
	}

	/*
	---------------------------------------------------------------------
	 * Applications
	 * ------------------------------------------------------------------- */

	/**
	 * {@inheritDoc}
	 */
	public function import_application( \WP_Post $post, $target_job_id, ImportLog $log ) {
		$fields = self::classify_applicant_meta( $this->applicant_meta( $post->ID ), (string) $post->post_title );

		$candidate_id = $this->upsert_candidate( $fields['name'], $fields['email'], $fields['phone'], $post, $log );
		if ( $candidate_id <= 0 ) {
			return 0;
		}

		// Simple Job Board DOES track application progress, in the free plugin:
		// `sjb_jobapp_status` is written as `new` on every submission and edited
		// from a meta box to `in-process`, `shortlisted`, `rejected` or
		// `selected`. Ignoring it (which this used to do, on the false premise
		// that free SJB has no workflow) reset every migrated application to a
		// live one in the first stage — a rejected candidate reappeared in the
		// pipeline, a hire lost their outcome, and the post-migration funnel was
		// fiction.
		$status = (string) get_post_meta( $post->ID, self::STATUS_META, true );
		$mapped = self::map_application_status( $status, $this->stages->for_job( (int) $target_job_id ) );

		if ( ! $mapped['matched'] && '' !== $status ) {
			$log->add(
				sprintf(
					/* translators: 1: source application status, 2: source application id. */
					__( 'Unmapped status "%1$s" on application %2$d; placed in the first stage.', 'vakanssi' ),
					sanitize_key( $status ),
					(int) $post->ID
				)
			);
		}

		$payload_extra = array() !== $fields['extras'] ? array( 'fields' => $fields['extras'] ) : array();

		$application_id = $this->insert_application_row( $post, $target_job_id, $candidate_id, $mapped, $payload_extra, $log );
		if ( $application_id <= 0 ) {
			return 0;
		}

		$letter = $this->applicant_notes( $fields, (int) $post->ID, $log );
		if ( '' !== $letter ) {
			$this->meta->add( $application_id, 'cover_letter', sanitize_textarea_field( $letter ) );
		}

		$this->import_resume( $post, $fields['resume'], $application_id, $candidate_id, $log );

		return $application_id;
	}

	/**
	 * All applicant post meta as a key => single-value map, unserialized.
	 *
	 * `get_post_meta( $id )` without a key returns RAW values (still
	 * serialized), so each first value is passed through
	 * {@see safe_unserialize()} (`unserialize()` with `allowed_classes => false`)
	 * before classification.
	 *
	 * @param int $post_id Source application id.
	 * @return array<string, mixed>
	 */
	private function applicant_meta( $post_id ) {
		$raw = get_post_meta( (int) $post_id );
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$meta = array();
		foreach ( $raw as $key => $values ) {
			if ( ! is_array( $values ) || array() === $values ) {
				continue;
			}
			$meta[ (string) $key ] = self::safe_unserialize( $values[0] );
		}

		return $meta;
	}

	/**
	 * Unserialize a raw meta value WITHOUT instantiating objects.
	 *
	 * The applicant controls these form-field values, so a plain
	 * `maybe_unserialize()` would be a PHP object-injection sink — an `O:`
	 * payload would run `__wakeup`/`__destruct` on unserialize even though the
	 * importer only ever consumes scalars and arrays. `allowed_classes => false`
	 * turns any object into an inert `__PHP_Incomplete_Class` with no magic
	 * methods fired. Serialized arrays (legitimate multi-value SJB fields) are
	 * still returned as arrays. (WordPress core happens to double-serialize
	 * such payloads on write today, but relying on that side effect as the
	 * only guard is fragile — this closes the sink directly.)
	 *
	 * @param mixed $value Raw meta value.
	 * @return mixed
	 */
	private static function safe_unserialize( $value ) {
		if ( ! is_string( $value ) || ! is_serialized( $value ) ) {
			return $value;
		}

		return unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- allowed_classes=>false makes this object-injection-safe on untrusted source meta.
	}

	/**
	 * The cover-letter text for the imported application: the recognised
	 * letter field, followed by every unrecognised (user-defined) form field
	 * as a labelled line — nothing the candidate submitted is dropped. Each
	 * preserved field is also logged.
	 *
	 * @param array<string, mixed> $fields    Classified applicant fields.
	 * @param int                  $source_id Source application id.
	 * @param ImportLog            $log       Import log.
	 * @return string
	 */
	private function applicant_notes( array $fields, $source_id, ImportLog $log ) {
		$letter = (string) $fields['letter'];

		if ( array() === $fields['extras'] ) {
			return $letter;
		}

		$lines = array();
		foreach ( $fields['extras'] as $label => $value ) {
			$lines[] = $label . ': ' . $value;
			$log->add(
				sprintf(
					/* translators: 1: form-field label, 2: source application id. */
					__( 'Unmapped applicant field "%1$s" on application %2$d; preserved in the application notes.', 'vakanssi' ),
					$label,
					(int) $source_id
				)
			);
		}

		$block = __( 'Imported form fields:', 'vakanssi' ) . "\n" . implode( "\n", $lines );

		return '' === $letter ? $block : $letter . "\n\n" . $block;
	}

	/**
	 * Copy the application's resume (if any) into protected storage: first
	 * media-library attachments filed as children of the applicant post, then
	 * resume-ish meta values (attachment id, URL, upload array, or path). A
	 * missing file logs and continues — never fatal.
	 *
	 * @param \WP_Post             $post           Source application post.
	 * @param array<string, mixed> $resume_meta    Resume-ish meta values, keyed by meta key.
	 * @param int                  $application_id New application id.
	 * @param int                  $candidate_id   Candidate id.
	 * @param ImportLog            $log            Import log.
	 * @return void
	 */
	private function import_resume( \WP_Post $post, array $resume_meta, $application_id, $candidate_id, ImportLog $log ) {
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
			$attached = (string) get_attached_file( (int) $child->ID );
			$this->import_attachment_file( (int) $child->ID, $application_id, $candidate_id, (int) $post->ID, $log, self::strip_upload_prefix( basename( $attached ) ) );
			return;
		}

		foreach ( $resume_meta as $value ) {
			$file = $this->resolve_file_reference( $value, (int) $post->ID, $log );
			if ( '' !== $file ) {
				$this->import_local_file( $file, $application_id, $candidate_id, (int) $post->ID, $log, self::strip_upload_prefix( basename( $file ) ) );
				return;
			}
		}

		$log->add(
			sprintf(
				/* translators: %d: source application id. */
				__( 'Application %d has no resume attachment.', 'vakanssi' ),
				(int) $post->ID
			)
		);
	}

	/*
	---------------------------------------------------------------------
	 * Pure classification helpers (unit-tested; no WordPress calls)
	 * ------------------------------------------------------------------- */

	/**
	 * Classify an applicant's post meta into candidate fields.
	 *
	 * The Simple Job Board application form is user-defined, so meta keys
	 * vary per site. Classification is heuristic:
	 *  - email  → the first meta VALUE that is a valid email address;
	 *  - name   → the first meta KEY containing `name` (else `$fallback_name`,
	 *             the applicant post title);
	 *  - phone  → the first key containing `phone`;
	 *  - letter → the first key containing `letter`, `cover`, or `message`;
	 *  - resume → every key containing `resume`, `cv`, or `attachment`
	 *             (raw values, resolved to files by the caller);
	 *  - extras → every other non-empty field, keyed by a humanised label —
	 *             preserved in the application notes/payload, never dropped.
	 *
	 * WordPress-internal keys (leading underscore) are ignored. Array values
	 * (serialized multi-value fields) are flattened to comma-separated text.
	 *
	 * @param array<string, mixed> $meta          Applicant meta, key => unserialized value.
	 * @param string               $fallback_name Fallback name (the post title).
	 * @return array{name: string, email: string, phone: string, letter: string, resume: array<string, mixed>, extras: array<string, string>}
	 */
	public static function classify_applicant_meta( array $meta, $fallback_name ) {
		$result = array(
			'name'   => '',
			'email'  => '',
			'phone'  => '',
			'letter' => '',
			'resume' => array(),
			'extras' => array(),
		);

		$candidates = array();
		foreach ( $meta as $key => $value ) {
			$key = (string) $key;
			// The status is read on its own and becomes the stage; kept here it
			// also landed in every application's notes as "Jobapp Status: new".
			if ( '' === $key || '_' === $key[0] || self::STATUS_META === $key ) {
				continue;
			}
			$candidates[ $key ] = array(
				'raw'  => $value,
				'flat' => self::flatten_value( $value ),
			);
		}

		// Email: the best-scoring address, not the first one encountered.
		//
		// Form fields are user-defined and arrive in the order the form defines
		// them, so "first value that looks like an email" handed the applicant's
		// identity to whichever address happened to come first. On a real form
		// with a referral field, `jobapp_referrer_email` sits above
		// `jobapp_email` and the imported candidate BECAME the referrer: the
		// applicant's own address survived only as a custom field, and every
		// later message, export, erasure request and dedupe decision pointed at
		// a member of staff. Same for the name, where `company_name` matched the
		// substring "name" before `full_name` did.
		$email_key = self::best_key( $candidates, self::EMAIL_KEYS, self::THIRD_PARTY_KEYS, true );
		if ( '' !== $email_key ) {
			$result['email'] = $candidates[ $email_key ]['flat'];
		}

		$name_key = self::best_key( $candidates, self::NAME_KEYS, self::THIRD_PARTY_KEYS, false, array( $email_key ) );
		if ( '' !== $name_key ) {
			$result['name'] = $candidates[ $name_key ]['flat'];
		}

		// Simple Job Board's own form splits the name in two; join them rather
		// than importing only the first half.
		$first = self::exact_key( $candidates, array( 'first_name', 'jobapp_first_name' ) );
		$last  = self::exact_key( $candidates, array( 'last_name', 'jobapp_last_name' ) );
		if ( '' !== $first || '' !== $last ) {
			$result['name'] = trim( $candidates[ $first ]['flat'] ?? '' ) . ' ' . trim( $candidates[ $last ]['flat'] ?? '' );
			$result['name'] = trim( $result['name'] );
			$name_key       = '';
		}
		$claimed = array_filter( array( $email_key, $name_key, $first, $last ) );

		foreach ( $candidates as $key => $field ) {
			if ( in_array( $key, $claimed, true ) ) {
				continue;
			}

			$haystack = strtolower( $key );

			if ( self::key_contains( $haystack, array( 'resume', 'cv', 'attachment' ) ) ) {
				$result['resume'][ $key ] = $field['raw'];
				continue;
			}
			if ( '' === $field['flat'] ) {
				continue;
			}
			if ( '' === $result['phone'] && false !== strpos( $haystack, 'phone' ) ) {
				$result['phone'] = $field['flat'];
				continue;
			}
			if ( '' === $result['letter'] && self::key_contains( $haystack, array( 'letter', 'cover', 'message' ) ) ) {
				$result['letter'] = $field['flat'];
				continue;
			}

			$result['extras'][ self::pretty_field_label( $key ) ] = $field['flat'];
		}

		if ( '' === $result['name'] ) {
			$result['name'] = trim( (string) $fallback_name );
		}

		return $result;
	}

	/**
	 * See {@see AbstractSource::applications_past_retention()}, with the
	 * {@see resolve_job_link()} meta fallback.
	 *
	 * @param int $after_id Import cursor.
	 * @return int
	 */
	public function applications_past_retention( $after_id = 0 ) {
		return self::count_past_import_retention( $this->applications_post_type(), $this->jobs_post_type(), self::JOB_LINK_META_KEYS, $after_id );
	}

	/**
	 * Resolve the source job id an application belongs to: `post_parent`
	 * when set, else the first positive-integer value under a known job-link
	 * meta key ({@see JOB_LINK_META_KEYS}) — defensive against Simple Job
	 * Board variants that store the link in meta instead of the parent.
	 *
	 * {@see \Vakanssi\Modules\Import\ImportRunner::run_applications_batch()}
	 * calls this when `post_parent` is 0, and
	 * AbstractSource::count_past_import_retention() mirrors the same rule in
	 * SQL for the Import screen's retention warning.
	 *
	 * @param int                  $post_parent Application `post_parent`.
	 * @param array<string, mixed> $meta        Applicant meta, key => value.
	 * @return int Source job id, or 0 when unlinked.
	 */
	public static function resolve_job_link( $post_parent, array $meta ) {
		if ( (int) $post_parent > 0 ) {
			return (int) $post_parent;
		}

		foreach ( self::JOB_LINK_META_KEYS as $key ) {
			if ( isset( $meta[ $key ] ) && is_numeric( $meta[ $key ] ) && (int) $meta[ $key ] > 0 ) {
				return (int) $meta[ $key ];
			}
		}

		return 0;
	}

	/**
	 * Strip Simple Job Board's on-disk upload prefix from a filename.
	 *
	 * SJB renames every uploaded resume to
	 * "{applicant_id}_{6-hex-random}-{original-name}" before storing it (see
	 * its process_applicant_form()). That prefix is SJB bookkeeping, not the
	 * candidate's filename — without stripping it, staff see
	 * "122_30cdc4-My-CV.pdf" instead of "My-CV.pdf" on imported applications.
	 * A name that doesn't match the pattern is returned unchanged. Pure.
	 *
	 * @param string $filename Basename of the SJB-stored file.
	 * @return string
	 */
	public static function strip_upload_prefix( $filename ) {
		return (string) preg_replace( '/^\d+_[0-9a-f]{6}-/i', '', (string) $filename );
	}

	/**
	 * Humanise a form-field meta key into a label: known prefixes removed,
	 * separators to spaces, words capitalised (`jobapp_portfolio_url` →
	 * "Portfolio Url").
	 *
	 * @param string $key Meta key.
	 * @return string
	 */
	public static function pretty_field_label( $key ) {
		$label = strtolower( trim( (string) $key ) );

		foreach ( self::FIELD_KEY_PREFIXES as $prefix ) {
			if ( 0 === strpos( $label, $prefix ) ) {
				$label = substr( $label, strlen( $prefix ) );
				break;
			}
		}

		$label = trim( str_replace( array( '-', '_' ), ' ', $label ) );

		return '' === $label ? (string) $key : ucwords( $label );
	}

	/**
	 * Flatten a meta value to plain text: scalars trimmed, arrays flattened
	 * recursively to a comma-separated list, anything else ''.
	 *
	 * @param mixed $value Raw meta value.
	 * @return string
	 */
	private static function flatten_value( $value ) {
		if ( is_scalar( $value ) ) {
			// Applicant-defined form values: strip tags so stored extras
			// (and the notes/payload they feed) can't carry HTML for a future
			// consumer to echo. wp_strip_all_tags falls back to strip_tags in
			// unit context where WP isn't loaded.
			$string = trim( (string) $value );
			return function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $string ) : trim( strip_tags( $string ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- pure fallback for the WP-free unit path.
		}

		if ( is_array( $value ) ) {
			$parts = array();
			foreach ( $value as $item ) {
				$flat = self::flatten_value( $item );
				if ( '' !== $flat ) {
					$parts[] = $flat;
				}
			}
			return implode( ', ', $parts );
		}

		return '';
	}

	/**
	 * Whether a value is an email address. Uses `is_email()` when WordPress
	 * is loaded, with a pure fallback so the classifier stays unit-testable.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	private static function looks_like_email( $value ) {
		if ( function_exists( 'is_email' ) ) {
			return (bool) is_email( $value );
		}

		return false !== filter_var( $value, FILTER_VALIDATE_EMAIL );
	}

	/**
	 * Whether a lowercased key contains any of the needles.
	 *
	 * @param string   $haystack Lowercased meta key.
	 * @param string[] $needles  Substrings to look for.
	 * @return bool
	 */
	private static function key_contains( $haystack, array $needles ) {
		foreach ( $needles as $needle ) {
			if ( false !== strpos( $haystack, $needle ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A field key with Simple Job Board's own prefixes removed, lowercased.
	 *
	 * @param string $key Raw meta key.
	 * @return string
	 */
	private static function bare_key( $key ) {
		$key = strtolower( (string) $key );
		foreach ( self::FIELD_KEY_PREFIXES as $prefix ) {
			if ( 0 === strpos( $key, $prefix ) ) {
				return substr( $key, strlen( $prefix ) );
			}
		}

		return $key;
	}

	/**
	 * The first field whose bare key is exactly one of `$wanted`.
	 *
	 * @param array<string, array{raw:mixed, flat:string}> $fields Candidate fields.
	 * @param string[]                                     $wanted Acceptable bare keys.
	 * @return string Matching key, or ''.
	 */
	private static function exact_key( array $fields, array $wanted ) {
		foreach ( $fields as $key => $field ) {
			if ( '' !== $field['flat'] && in_array( self::bare_key( $key ), $wanted, true ) ) {
				return (string) $key;
			}
		}

		return '';
	}

	/**
	 * Pick the field most likely to hold the applicant's own detail.
	 *
	 * Scored rather than first-match, and the score is dominated by the KEY, not
	 * by position: an exact canonical key (`email`, `full_name`) beats a key that
	 * merely contains the word, which beats a bare value that happens to look
	 * right. Anything naming a third party ({@see THIRD_PARTY_KEYS}) is excluded
	 * outright — a referrer's address is not a weaker candidate for the
	 * applicant's identity, it is a wrong one.
	 *
	 * Returns '' when nothing qualifies, which leaves the caller's fallback
	 * (the post title, for a name) in charge rather than guessing.
	 *
	 * @param array<string, array{raw:mixed, flat:string}> $fields     Candidate fields.
	 * @param string[]                                     $canonical  Preferred bare keys, best first.
	 * @param string[]                                     $forbidden  Key fragments that disqualify a field.
	 * @param bool                                         $must_email Whether the value has to be an address.
	 * @param string[]                                     $skip       Keys already claimed.
	 * @return string Winning key, or ''.
	 */
	private static function best_key( array $fields, array $canonical, array $forbidden, $must_email = false, array $skip = array() ) {
		$best       = '';
		$best_score = 0;

		foreach ( $fields as $key => $field ) {
			if ( '' === $field['flat'] || in_array( (string) $key, $skip, true ) ) {
				continue;
			}

			$bare = self::bare_key( $key );

			if ( self::key_contains( $bare, $forbidden ) ) {
				continue;
			}
			if ( $must_email && ! self::looks_like_email( $field['flat'] ) ) {
				continue;
			}

			$score = 0;
			$exact = array_search( $bare, $canonical, true );
			if ( false !== $exact ) {
				// Earlier entries in $canonical are better; keep them above every
				// non-exact match.
				$score = 100 - (int) $exact;
			} elseif ( self::key_contains( $bare, $canonical ) ) {
				$score = 10;
			} elseif ( $must_email ) {
				// The value is an address but the key says nothing useful. Usable
				// as a last resort, never over a key that names the applicant.
				$score = 1;
			}

			if ( $score > $best_score ) {
				$best_score = $score;
				$best       = (string) $key;
			}
		}

		return $best;
	}
}
