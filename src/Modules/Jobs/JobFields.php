<?php
/**
 * Job custom fields (structured model) and the editor meta box.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Core\DesignTokens;
use Vakanssi\Modules\Intake\LinkedInLink;
use Vakanssi\Security\Capabilities;
use Vakanssi\Support\EmailInput;
use Vakanssi\Support\Iso;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Owns the structured job fields that feed the visible job details, the careers
 * listing, and the Google-for-Jobs schema — a single normalised source so the
 * markup and the visible page can never diverge.
 *
 * Model highlights:
 *   - Location is structured (street/locality/region/postal/country) for physical
 *     jobs, plus a separate eligible-country list for remote roles, plus an
 *     optional free-text display label.
 *   - Salary has an explicit mode (hidden / exact / range), decimal amounts, and
 *     never guesses a currency.
 *   - Employment type is multi-valued.
 *   - The closing date is interpreted at end-of-day in the SITE timezone.
 *
 * Backward compatibility: {@see get()} falls back to the legacy single-value
 * employment key and infers a salary mode from legacy min/max so 0.1.0 jobs keep
 * rendering after the model change.
 */
class JobFields {

	/**
	 * The prefix every job field shares.
	 *
	 * Used by the REST guard below to decide what belongs to this plugin,
	 * rather than a second hand-maintained list of keys that a newly added
	 * field would silently miss.
	 */
	const META_PREFIX = '_vakanssi_job_';

	const META_WORKPLACE         = '_vakanssi_job_workplace';
	const META_DISPLAY_LABEL     = '_vakanssi_job_location';
	const META_STREET            = '_vakanssi_job_street';
	const META_LOCALITY          = '_vakanssi_job_locality';
	const META_REGION            = '_vakanssi_job_region';
	const META_POSTAL            = '_vakanssi_job_postal';
	const META_COUNTRY           = '_vakanssi_job_country';
	const META_REMOTE_COUNTRIES  = '_vakanssi_job_remote_countries';
	const META_SALARY_MODE       = '_vakanssi_job_salary_mode';
	const META_SALARY_MIN        = '_vakanssi_job_salary_min';
	const META_SALARY_MAX        = '_vakanssi_job_salary_max';
	const META_SALARY_CURRENCY   = '_vakanssi_job_salary_currency';
	const META_SALARY_UNIT       = '_vakanssi_job_salary_unit';
	const META_EMPLOYMENT        = '_vakanssi_job_employment_types';
	const META_EMPLOYMENT_LEGACY = '_vakanssi_job_employment_type';
	const META_VALID_THROUGH     = '_vakanssi_job_valid_through';
	const META_APPLY_URL         = '_vakanssi_job_apply_url';
	const META_IDENTIFIER        = '_vakanssi_job_identifier';
	const META_NOTIFY_EMAIL      = '_vakanssi_job_notify_email';

	/**
	 * ISO 4217 currencies whose amounts are written with three decimals, so an
	 * imported "800.000" is 800, not 800,000 ({@see parse_salary_amount()}).
	 * Not IQD: its minor unit is never used, and "750.000" there is 750,000.
	 *
	 * @var string[]
	 */
	const THREE_DECIMAL_CURRENCIES = array( 'BHD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' );

	/**
	 * Plain-text scalar fields the Job details meta box posts. {@see save()}
	 * reads these by name; `vakanssi_employment` (an array),
	 * `vakanssi_apply_url` and `vakanssi_notify_email` are read on their own.
	 */
	const POSTED_FIELDS = array(
		'vakanssi_workplace',
		'vakanssi_label',
		'vakanssi_street',
		'vakanssi_region',
		'vakanssi_postal',
		'vakanssi_country',
		'vakanssi_location_term',
		'vakanssi_locality',
		'vakanssi_remote_countries',
		'vakanssi_salary_mode',
		'vakanssi_salary_min',
		'vakanssi_salary_max',
		'vakanssi_salary_currency',
		'vakanssi_salary_unit',
		'vakanssi_valid_through',
	);

	/**
	 * Job meta that describes the ROLE, and so belongs to any copy of it.
	 *
	 * Used by two callers that must agree: JobDuplicator, which clones a job,
	 * and the Polylang bridge, which hands Polylang the keys to carry across
	 * when a translation is created. They disagreed once already -- see
	 * non_transferable_meta() -- which is why the list lives here rather than in
	 * either of them.
	 *
	 * @return array<int, string>
	 */
	public static function detail_meta_keys() {
		return array(
			self::META_WORKPLACE,
			self::META_DISPLAY_LABEL,
			self::META_STREET,
			self::META_LOCALITY,
			self::META_REGION,
			self::META_POSTAL,
			self::META_COUNTRY,
			self::META_REMOTE_COUNTRIES,
			self::META_SALARY_MODE,
			self::META_SALARY_MIN,
			self::META_SALARY_MAX,
			self::META_SALARY_CURRENCY,
			self::META_SALARY_UNIT,
			self::META_EMPLOYMENT,
			self::META_EMPLOYMENT_LEGACY,
			self::META_VALID_THROUGH,
			self::META_APPLY_URL,
			self::META_NOTIFY_EMAIL,
		);
	}

	/**
	 * Job meta that must NEVER be carried to a copy of a job.
	 *
	 * Both entries are here because they describe THIS post rather than the
	 * role, and copying either produces a copy that behaves wrongly:
	 *
	 * - The identifier is minted per job; two jobs sharing one is exactly what
	 *   it exists to prevent.
	 * - The expiry-purge marker records that a job's caches have already been
	 *   cleared. JobDuplicator copies every `_vakanssi_job_*` key it finds, so
	 *   from the moment that marker was added, duplicating an already-expired
	 *   job produced a clone flagged as swept: its caches would never be purged
	 *   when it closed. Nothing declared the key uncopyable, because there was
	 *   nowhere to declare it.
	 *
	 * @return array<int, string>
	 */
	public static function non_transferable_meta() {
		return array(
			self::META_IDENTIFIER,
			'_vakanssi_job_expiry_purged',
		);
	}

	const META_BOX_ID = 'vakanssi_job_details';

	/**
	 * Handle of the block-editor-only script that opens the "Meta Boxes" pane
	 * by default on job screens ({@see enqueue_block_editor_assets()}).
	 */
	const PANE_SCRIPT_HANDLE = 'vakanssi-job-editor-pane';

	/**
	 * Optional job-detail fields whose visibility the site owner can toggle.
	 * These are the fields that are optional in Google's JobPosting schema, so
	 * hiding them is safe; the required fields (title, description, datePosted,
	 * organisation, location) are never toggleable here.
	 */
	const DETAIL_FIELDS = array( 'salary', 'employment', 'closing' );

	/**
	 * Visibility map for the optional detail fields. Drives BOTH the on-page
	 * details block and the JobPosting structured data, so the two never
	 * disagree: a field the owner unchecks is dropped from each.
	 *
	 * @return array<string, bool> Field key => shown.
	 */
	public static function detail_field_visibility() {
		$hidden = (array) vakanssi_setting( 'hidden_detail_fields', array() );
		$map    = array();
		foreach ( self::DETAIL_FIELDS as $key ) {
			$map[ $key ] = ! in_array( $key, $hidden, true );
		}

		/**
		 * Filter which optional job-detail fields are shown. This drives the
		 * visible details block AND the JobPosting schema together, so structured
		 * data never advertises a field the page hides. Return a map of
		 * field key => bool.
		 *
		 * @param array<string, bool> $map Visibility by field key (salary, employment, closing).
		 */
		return (array) apply_filters( 'vakanssi/jobs/field_visibility', $map );
	}

	/**
	 * Whether one optional detail field is shown. Unknown keys default to
	 * visible, so a partial filter map never hides a field by omission.
	 *
	 * @param string $key Field key.
	 * @return bool
	 */
	public static function detail_field_visible( $key ) {
		$map = self::detail_field_visibility();

		return ! array_key_exists( $key, $map ) || ! empty( $map[ $key ] );
	}

	/**
	 * Allowed workplace types.
	 *
	 * @return array<string, string>
	 */
	public static function workplace_types() {
		return array(
			'onsite' => __( 'On-site', 'vakanssi' ),
			'hybrid' => __( 'Hybrid', 'vakanssi' ),
			'remote' => __( 'Remote', 'vakanssi' ),
		);
	}

	/**
	 * Meta query matching OPEN jobs: no closing date, an empty one, or one
	 * today/later (site timezone). Shared by the [vakanssi_jobs] listing and
	 * the archive main query so the two can never disagree about what counts.
	 *
	 * @return array<int|string, mixed>
	 */
	public static function open_jobs_meta_query() {
		return array(
			'relation' => 'OR',
			array(
				'key'     => self::META_VALID_THROUGH,
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => self::META_VALID_THROUGH,
				'value'   => '',
				'compare' => '=',
			),
			array(
				'key'     => self::META_VALID_THROUGH,
				'value'   => current_time( 'Y-m-d' ),
				'compare' => '>=',
				'type'    => 'DATE',
			),
		);
	}

	/**
	 * The job's closing date, raw as stored (Y-m-d, or '' when open-ended).
	 *
	 * The single reader for this meta key. Answering "has this job closed?" via
	 * the full {@see self::get()} model costs fifteen meta reads, which matters
	 * when a sitemap asks it once per entry — but the two must never disagree,
	 * so `get()` reads through here as well.
	 *
	 * @param int $post_id Job id.
	 * @return string
	 */
	public function closing_date( $post_id ) {
		return (string) get_post_meta( (int) $post_id, self::META_VALID_THROUGH, true );
	}

	/**
	 * Meta query matching CLOSED jobs — the exact complement of
	 * {@see self::open_jobs_meta_query()}: a closing date that is set, not
	 * empty, and earlier than today in site timezone (a job closing today is
	 * still open until 23:59:59, matching JobFields::closing_timestamp()).
	 *
	 * Kept next to its complement on purpose: the two are used to include and
	 * exclude the same jobs from different surfaces, and must never drift.
	 *
	 * @return array<int|string, mixed>
	 */
	public static function expired_jobs_meta_query() {
		return array(
			'relation' => 'AND',
			array(
				'key'     => self::META_VALID_THROUGH,
				'compare' => 'EXISTS',
			),
			array(
				'key'     => self::META_VALID_THROUGH,
				'value'   => '',
				'compare' => '!=',
			),
			array(
				'key'     => self::META_VALID_THROUGH,
				'value'   => current_time( 'Y-m-d' ),
				'compare' => '<',
				'type'    => 'DATE',
			),
		);
	}

	/**
	 * Allowed schema employmentType values (Google-supported).
	 *
	 * @return array<string, string>
	 */
	public static function employment_types() {
		return array(
			'FULL_TIME'  => __( 'Full-time', 'vakanssi' ),
			'PART_TIME'  => __( 'Part-time', 'vakanssi' ),
			'CONTRACTOR' => __( 'Contract', 'vakanssi' ),
			'TEMPORARY'  => __( 'Temporary', 'vakanssi' ),
			'INTERN'     => __( 'Internship', 'vakanssi' ),
			'VOLUNTEER'  => __( 'Volunteer', 'vakanssi' ),
			'PER_DIEM'   => __( 'Per diem', 'vakanssi' ),
			'OTHER'      => __( 'Other', 'vakanssi' ),
		);
	}

	/**
	 * Allowed salary units (schema unitText).
	 *
	 * @return array<string, string>
	 */
	public static function salary_units() {
		return array(
			'HOUR'  => __( 'per hour', 'vakanssi' ),
			'DAY'   => __( 'per day', 'vakanssi' ),
			'WEEK'  => __( 'per week', 'vakanssi' ),
			'MONTH' => __( 'per month', 'vakanssi' ),
			'YEAR'  => __( 'per year', 'vakanssi' ),
		);
	}

	/**
	 * Compact salary summary for listing chips (currency once), or '' when the
	 * salary is hidden or has no currency. Shares the schema's amount formatting
	 * so the listing and single-job page agree.
	 *
	 * @param array<string, mixed> $salary Salary sub-model from get()['salary'].
	 * @return string
	 */
	public static function salary_summary( array $salary ) {
		$parts = self::salary_parts( $salary );
		if ( '' === $parts['amount'] ) {
			return '';
		}

		return trim( $parts['amount'] . ( '' !== $parts['unit'] ? ' ' . $parts['unit'] : '' ) );
	}

	/**
	 * The salary summary in its two halves: the amount ("EUR 4,000–5,500") and
	 * the period ("per month"). Both '' when salary_summary() would be ''.
	 *
	 * The candidate pages print the amount as one unbreakable chunk, so a narrow
	 * line can break before the period but never between the currency and its
	 * number (at 375px the careers row used to end a line on a bare "EUR").
	 * salary_summary() is built from these, so the joined string and the split
	 * markup cannot drift apart.
	 *
	 * @param array<string, mixed> $salary Salary sub-model from get()['salary'].
	 * @return array{amount: string, unit: string}
	 */
	public static function salary_parts( array $salary ) {
		$none = array(
			'amount' => '',
			'unit'   => '',
		);
		if ( 'hidden' === $salary['mode'] || '' === $salary['currency'] ) {
			return $none;
		}

		$units = self::salary_units();
		$unit  = isset( $units[ $salary['unit'] ] ) ? $units[ $salary['unit'] ] : '';
		$cur   = $salary['currency'];

		if ( 'exact' === $salary['mode'] && '' !== $salary['min'] ) {
			$amount = $cur . ' ' . number_format_i18n( (float) $salary['min'] );
		} elseif ( '' !== $salary['min'] && '' !== $salary['max'] ) {
			$amount = $cur . ' ' . number_format_i18n( (float) $salary['min'] ) . '–' . number_format_i18n( (float) $salary['max'] );
		} else {
			return $none;
		}

		return array(
			'amount' => trim( $amount ),
			'unit'   => $unit,
		);
	}

	/**
	 * Escaped salary markup for a candidate page: the amount wrapped in a
	 * `vakanssi-salary-amount` span (styled `white-space: nowrap`), then the
	 * period as plain text. '' when there is no salary to show.
	 *
	 * A range is two unbreakable parts inside that span, "EUR 4,000–" and
	 * "5,500" (class `vakanssi-salary-part`), so the only place it can break
	 * is after the dash, and only when the whole range is wider than the
	 * line: a 9-digit range was clipped in a 320px grid card. The text is
	 * the same.
	 *
	 * @param array<string, mixed> $salary Salary sub-model from get()['salary'].
	 * @return string
	 */
	public static function salary_html( array $salary ) {
		$parts = self::salary_parts( $salary );
		if ( '' === $parts['amount'] ) {
			return '';
		}

		$dash   = strpos( $parts['amount'], '–' );
		$amount = false === $dash
			? '<span class="vakanssi-salary-amount">' . esc_html( $parts['amount'] ) . '</span>'
			: '<span class="vakanssi-salary-amount vakanssi-salary-amount--range"><span class="vakanssi-salary-part">' . esc_html( substr( $parts['amount'], 0, $dash + strlen( '–' ) ) ) . '</span><span class="vakanssi-salary-part">' . esc_html( substr( $parts['amount'], $dash + strlen( '–' ) ) ) . '</span></span>';

		return $amount . ( '' !== $parts['unit'] ? ' ' . esc_html( $parts['unit'] ) : '' );
	}

	/**
	 * Allowed salary modes.
	 *
	 * @return array<string, string>
	 */
	public static function salary_modes() {
		return array(
			'hidden' => __( 'Hidden', 'vakanssi' ),
			'exact'  => __( 'Exact amount', 'vakanssi' ),
			'range'  => __( 'Range', 'vakanssi' ),
		);
	}

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'init', array( $this, 'register_meta' ) );
		add_filter( 'rest_prepare_' . JobPostType::POST_TYPE, array( $this, 'withhold_protected_job_fields' ), 10, 3 );
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		// After every plugin has registered (the post-type action fires after the
		// generic one), move Job details to the front of the normal/high bucket.
		add_action( 'add_meta_boxes_' . JobPostType::POST_TYPE, array( $this, 'pin_meta_box_first' ), PHP_INT_MAX );
		// ...and keep it there once the user has a saved box order (see below).
		add_filter( 'get_user_option_meta-box-order_' . JobPostType::POST_TYPE, array( $this, 'keep_meta_box_pinned' ) );
		add_action( 'save_post_' . JobPostType::POST_TYPE, array( $this, 'save' ), 10, 2 );
		add_filter( 'postbox_classes_' . JobPostType::POST_TYPE . '_' . self::META_BOX_ID, array( $this, 'force_meta_box_open' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_editor_assets' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_block_editor_assets' ) );
	}

	/**
	 * Blank the job fields for a REST reader who may not open the job.
	 *
	 * WHY THIS EXISTS
	 * ---------------
	 * Every field below is `show_in_rest => true` on purpose: a public job's
	 * facts are public, and headless sites read them. Core does the matching
	 * thing for a PASSWORD-protected post by blanking `content` and `excerpt`,
	 * but it has never gated registered meta on the password. So while the job
	 * page and the careers listing were being taught to withhold a protected
	 * role, its salary, location and closing date stayed one anonymous GET
	 * away, and the fix would have been a claim rather than a fact.
	 *
	 * The entitlement test follows core's
	 * `WP_REST_Posts_Controller::can_access_password_content()` in spirit:
	 * whoever can edit the post, or supplies the right password, reads
	 * everything. That includes the block editor, which talks to this
	 * endpoint. It is the same test as
	 * {@see \Vakanssi\Modules\Jobs\JobTaxonomies} applies to a job's teams,
	 * which documents where it differs from core.
	 *
	 * Fields are matched by {@see self::META_PREFIX} rather than a list, so a
	 * field added later is covered without anyone remembering to add it twice.
	 * They are blanked rather than removed because the endpoint's schema
	 * advertises them, and every one is registered as a string.
	 *
	 * @param mixed $response Prepared response (WP_REST_Response).
	 * @param mixed $post     The job (WP_Post).
	 * @param mixed $request  The request (WP_REST_Request).
	 * @return mixed
	 */
	public function withhold_protected_job_fields( $response, $post, $request ) {
		if ( ! $response instanceof \WP_REST_Response || ! $post instanceof \WP_Post ) {
			return $response;
		}

		$password = (string) $post->post_password;
		if ( '' === $password ) {
			return $response;
		}

		if ( current_user_can( 'edit_post', $post->ID ) ) {
			return $response;
		}

		// Compared against '' and not with empty(): "0" is a valid post
		// password, and treating it as absent would lock out the one reader
		// entitled to the fields.
		$supplied = $request instanceof \WP_REST_Request ? (string) $request->get_param( 'password' ) : '';
		if ( '' !== $supplied && hash_equals( $password, $supplied ) ) {
			return $response;
		}

		$data = $response->get_data();
		if ( ! is_array( $data ) || ! isset( $data['meta'] ) || ! is_array( $data['meta'] ) ) {
			return $response;
		}

		foreach ( array_keys( $data['meta'] ) as $key ) {
			if ( 0 === strpos( (string) $key, self::META_PREFIX ) ) {
				$data['meta'][ $key ] = '';
			}
		}

		$response->set_data( $data );

		return $response;
	}

	/**
	 * Register post meta with per-field sanitisation + REST exposure.
	 *
	 * @return void
	 */
	public function register_meta() {
		$auth = function () {
			return current_user_can( Capabilities::MANAGE_JOBS );
		};

		$fields = array(
			self::META_WORKPLACE        => array( $this, 'sanitize_workplace' ),
			self::META_DISPLAY_LABEL    => 'sanitize_text_field',
			self::META_STREET           => 'sanitize_text_field',
			// Before the city: the REST API writes meta in this order, and a
			// city written over REST files the job under a location term that
			// takes the job's country (LocationTermSync::follow_written_city()).
			self::META_COUNTRY          => array( $this, 'sanitize_country' ),
			self::META_LOCALITY         => 'sanitize_text_field',
			self::META_REGION           => 'sanitize_text_field',
			self::META_POSTAL           => 'sanitize_text_field',
			self::META_REMOTE_COUNTRIES => array( $this, 'sanitize_country_list' ),
			self::META_SALARY_MODE      => array( $this, 'sanitize_salary_mode' ),
			self::META_SALARY_MIN       => array( $this, 'sanitize_decimal' ),
			self::META_SALARY_MAX       => array( $this, 'sanitize_decimal' ),
			self::META_SALARY_CURRENCY  => array( $this, 'sanitize_currency' ),
			self::META_SALARY_UNIT      => array( $this, 'sanitize_unit' ),
			self::META_EMPLOYMENT       => array( $this, 'sanitize_employment_list' ),
			self::META_VALID_THROUGH    => array( $this, 'sanitize_date' ),
			self::META_APPLY_URL        => 'esc_url_raw',
			self::META_IDENTIFIER       => 'sanitize_text_field',
		);

		// The city and the shown location can hold an HTML-encoded name copied
		// from a term ("Haifa &amp; Krayot", see locality()); the REST API
		// returns them as the plain text they stand for, never as markup.
		$plain_in_rest = array(
			'prepare_callback' => static function ( $value ) {
				return is_string( $value ) ? TermNames::plain_text( $value ) : $value;
			},
		);

		foreach ( $fields as $key => $sanitizer ) {
			register_post_meta(
				JobPostType::POST_TYPE,
				$key,
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => in_array( $key, array( self::META_LOCALITY, self::META_DISPLAY_LABEL ), true ) ? $plain_in_rest : true,
					'sanitize_callback' => $sanitizer,
					'auth_callback'     => $auth,
				)
			);
		}

		// Registered separately with show_in_rest disabled: this is an internal
		// notification address, not job content, and must not be readable by
		// anonymous REST requests (the job CPT is public + show_in_rest).
		register_post_meta(
			JobPostType::POST_TYPE,
			self::META_NOTIFY_EMAIL,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => false,
				// Same strict rule as the meta-box save path: an address that
				// sanitisation would have rewritten is dropped, not stored.
				'sanitize_callback' => static function ( $value ) {
					$clean = EmailInput::validated_or_blank( $value );
					return null === $clean ? '' : $clean;
				},
				'auth_callback'     => $auth,
			)
		);
	}

	/**
	 * Register the job-details meta box.
	 *
	 * @return void
	 */
	public function add_meta_box() {
		add_meta_box(
			self::META_BOX_ID,
			__( 'Job details', 'vakanssi' ),
			array( $this, 'render_meta_box' ),
			JobPostType::POST_TYPE,
			'normal',
			'high'
		);
	}

	/**
	 * Put Job details first among the meta boxes on the job editor.
	 *
	 * `normal`/`high` only guarantees a place above core's boxes. Inside the
	 * `high` bucket WordPress keeps registration order, so any plugin that also
	 * uses `high` and registers earlier (Yoast and Rank Math use `high`; an ACF
	 * field group does too, and ACF loads before us alphabetically) renders above
	 * the fields a job needs to be eligible for Google for Jobs at all. Once every
	 * plugin has registered, move ours to the front of that bucket, in both the
	 * classic editor and the block editor's meta-box pane.
	 *
	 * This alone is not enough once the user has a saved box order, because that
	 * order is applied at render time, after this runs, and it moves our box out
	 * of `high` entirely. {@see keep_meta_box_pinned()} handles that half. A
	 * deliberate drag still wins; see there for exactly when.
	 *
	 * @return void
	 */
	public function pin_meta_box_first() {
		global $wp_meta_boxes;

		$screen = JobPostType::POST_TYPE;
		if ( empty( $wp_meta_boxes[ $screen ]['normal']['high'][ self::META_BOX_ID ] ) ) {
			// Not registered (or removed by another plugin: a `false` sentinel).
			return;
		}

		$bucket = $wp_meta_boxes[ $screen ]['normal']['high'];
		$ours   = $bucket[ self::META_BOX_ID ];
		unset( $bucket[ self::META_BOX_ID ] );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- $wp_meta_boxes is the registry add_meta_box() writes to; reordering our own entry within it is the only way to control box order.
		$wp_meta_boxes[ $screen ]['normal']['high'] = array( self::META_BOX_ID => $ours ) + $bucket;
	}

	/**
	 * Keep Job details out of the "sorted" bucket while the user's own order
	 * already puts it first.
	 *
	 * {@see do_meta_boxes()} re-registers every id named in the saved
	 * `meta-box-order_{screen}` option with the `sorted` priority, then renders
	 * the priorities in the order high, sorted, core, default, low. So once any
	 * order has been saved for this screen, our box lives in `sorted` while a
	 * plugin activated *later* is not in that saved list at all, stays in `high`,
	 * and renders above it. Activating Yoast did exactly that: its box jumped
	 * above Job details even though the saved order named Job details as the
	 * first box in `normal`. {@see pin_meta_box_first()} cannot help, because it
	 * orders within `high`, which ours has already been pulled out of.
	 *
	 * Dropping our id from the `normal` list leaves the box in `normal`/`high`,
	 * where pin_meta_box_first() holds it at the front, ahead of any other
	 * plugin's `high` box.
	 *
	 * A deliberate drag is still honoured. This only acts while our box is
	 * *already* first in `normal`: move anything above it, or move it to another
	 * context, and the saved order is returned untouched. WordPress saves the
	 * full rendered order on every drag, so the two stay consistent.
	 *
	 * @param mixed $order Saved order (context => comma-separated ids), or false.
	 * @return mixed
	 */
	public function keep_meta_box_pinned( $order ) {
		if ( ! is_array( $order ) || empty( $order['normal'] ) || ! is_string( $order['normal'] ) ) {
			return $order;
		}

		$ids = array_values( array_filter( array_map( 'trim', explode( ',', $order['normal'] ) ) ) );
		if ( empty( $ids ) || self::META_BOX_ID !== $ids[0] ) {
			// The user put another box above ours, or moved ours elsewhere.
			return $order;
		}

		array_shift( $ids );
		$order['normal'] = implode( ',', $ids );

		return $order;
	}

	/**
	 * Force the Job details box open on every render (still collapsible in-session).
	 *
	 * @param string[] $classes Postbox wrapper classes.
	 * @return string[]
	 */
	public function force_meta_box_open( $classes ) {
		// Escaped on the way out: core implodes these into class="postbox …"
		// without escaping them (wp-admin/includes/template.php, do_meta_boxes()).
		return array_map( 'esc_attr', array_values( array_diff( (array) $classes, array( 'closed' ) ) ) );
	}

	/**
	 * Enqueue the job-editor CSS/JS, scoped to the job post.php/post-new.php screens.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_editor_assets( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || JobPostType::POST_TYPE !== $screen->post_type ) {
			return;
		}

		wp_enqueue_style(
			'vakanssi-job-editor',
			VAKANSSI_PLUGIN_URL . 'assets/css/job-editor.css',
			array( DesignTokens::HANDLE ),
			$this->asset_version( 'assets/css/job-editor.css' )
		);
		wp_enqueue_script(
			'vakanssi-job-editor',
			VAKANSSI_PLUGIN_URL . 'assets/js/job-editor.js',
			array(),
			$this->asset_version( 'assets/js/job-editor.js' ),
			true
		);
	}

	/**
	 * Block editor only: open the "Meta Boxes" pane by default on job screens.
	 *
	 * WordPress 7.0 hides the contents of the pane that hosts classic meta boxes
	 * under the block canvas whenever the `metaBoxesMainIsOpen` preference is
	 * not true, and core sets no default, so a user who has never clicked the
	 * "Meta Boxes" bar cannot see the Job details box (location, employment
	 * type, salary: the JobPosting fields) on Add New Job. 6.7 only collapsed
	 * it on short viewports. The script registers `true` as a preference
	 * DEFAULT via `wp.data.dispatch( 'core/preferences' ).setDefaults()`, which
	 * yields to any choice the user has saved, so collapsing it later still
	 * sticks. The classic editor needs nothing: {@see force_meta_box_open()}
	 * keeps the box open there, and this hook never fires on that path.
	 *
	 * `enqueue_block_editor_assets` also fires in the Site Editor and the block
	 * widgets screen, where the current screen has no job post type; the guard
	 * keeps the default scoped to job post.php/post-new.php.
	 *
	 * @return void
	 */
	public function enqueue_block_editor_assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || JobPostType::POST_TYPE !== $screen->post_type ) {
			return;
		}

		wp_enqueue_script(
			self::PANE_SCRIPT_HANDLE,
			VAKANSSI_PLUGIN_URL . 'assets/js/job-editor-pane.js',
			array( 'wp-data', 'wp-preferences' ),
			$this->asset_version( 'assets/js/job-editor-pane.js' ),
			true
		);
	}

	/**
	 * Cache-busting version for a bundled asset: its file mtime when available,
	 * falling back to the plugin version. Ensures build-free source changes reach
	 * the browser without a plugin-version bump.
	 *
	 * @param string $relative Path relative to the plugin dir.
	 * @return string
	 */
	private function asset_version( $relative ) {
		$file = VAKANSSI_PLUGIN_DIR . $relative;

		return file_exists( $file ) ? (string) filemtime( $file ) : VAKANSSI_VERSION;
	}

	/**
	 * Render the job-details meta box.
	 *
	 * Contract: conditional rows (address vs. remote-countries; salary
	 * unit/min/currency/max) are hidden purely via the `vakanssi-hidden` CSS
	 * class, driven by data-hp-workplace / data-hp-salary token lists (see
	 * assets/js/job-editor.js). Inputs inside a hidden row are never
	 * `disabled`, cleared, or renamed — they still submit on save, so a value
	 * entered for an inactive mode is preserved in postmeta and simply
	 * ignored by the consumers that branch on workplace/salary mode
	 * (JobPostingSchema, JobDetails, JobEligibility). Toggling back to that
	 * mode resurrects the old value. This is intentional: it avoids data loss
	 * from a stray toggle and keeps the save path identical to before this
	 * redesign.
	 *
	 * @param \WP_Post $post Current job post.
	 * @return void
	 */
	public function render_meta_box( $post ) {
		wp_nonce_field( 'vakanssi_save_job', 'vakanssi_job_nonce' );
		$v = $this->get( $post->ID );

		// Eligibility panel: rendered server-side so it works with no JS, and
		// upgraded into a live "readiness" checklist by job-editor.js, which
		// re-measures title, description and publish state from the editor as
		// they change. The snapshot is its fallback when no editor is
		// readable, computed by the same JobEligibility rules, plus whether a
		// built-in apply path exists (which only the server can know).
		$eligibility = ( new JobEligibility( $this ) )->evaluate( $post->ID );
		$this->localize_readiness(
			array(
				'published'    => ( 'publish' === $post->post_status ),
				'passwordOk'   => ( '' === (string) $post->post_password ),
				'title'        => JobEligibility::has_title( $post ),
				'description'  => JobEligibility::description_publishes( $post ),
				// The text the verdicts above were measured on, with every
				// space removed (JobEligibility::text_key()). While the
				// editor's body and excerpt still give the same key, the
				// checklist keeps the server's description verdict, which
				// also knows what shortcodes and synced patterns publish.
				'bodyKey'      => JobEligibility::text_key( $post->post_content ),
				'excerptKey'   => JobEligibility::text_key( $post->post_excerpt ),
				'builtinApply' => (bool) apply_filters( 'vakanssi/jobs/has_apply_path', false, $post->ID ),
			)
		);

		$mode = $v['salary']['mode'];

		// Pre-hidden state (D2: no FOUC): PHP applies the same hidden class the
		// JS would apply for the saved values, so the box degrades gracefully
		// with JS disabled/unavailable — everything is simply visible. The same
		// class pre-hides the inactive tab panels; with no JS (no `body.js`)
		// every panel and field is simply shown and still submits.
		$hide = static function ( $current, array $shown_when ) {
			return in_array( $current, $shown_when, true ) ? '' : ' vakanssi-hidden';
		};

		// The 5 field sections regroup into 3 tabs; a job is filled in one
		// sitting, so the readiness checklist above stays visible across tabs
		// and each tab carries a completion dot — nothing eligibility-critical
		// is ever hidden behind an unopened tab.
		$tabs = array(
			'workplace' => __( 'Workplace & location', 'vakanssi' ),
			'comp'      => __( 'Compensation', 'vakanssi' ),
			'app'       => __( 'Employment & application', 'vakanssi' ),
		);
		?>
		<div class="vakanssi-jf vakanssi-jf--tabbed">
			<div class="vakanssi-jf__readiness" data-hp-readiness>
				<?php $this->render_eligibility_panel( $eligibility ); ?>
			</div>

			<div class="vakanssi-jf__tabs" role="tablist" aria-label="<?php esc_attr_e( 'Job detail sections', 'vakanssi' ); ?>">
				<?php
				$first = true;
				foreach ( $tabs as $key => $label ) :
					?>
					<button type="button" class="vakanssi-jf__tab<?php echo $first ? ' is-active' : ''; ?>"
						role="tab" id="hp-jftab-<?php echo esc_attr( $key ); ?>"
						aria-controls="hp-jfpanel-<?php echo esc_attr( $key ); ?>"
						aria-selected="<?php echo $first ? 'true' : 'false'; ?>"
						tabindex="<?php echo $first ? '0' : '-1'; ?>"
						data-hp-tab="<?php echo esc_attr( $key ); ?>">
						<span class="vakanssi-jf__tablabel"><?php echo esc_html( $label ); ?></span>
						<span class="vakanssi-jf__tabdot" aria-hidden="true"></span>
					</button>
					<?php
					$first = false;
				endforeach;
				?>
			</div>

			<div class="vakanssi-jf__panel" role="tabpanel" id="hp-jfpanel-workplace" aria-labelledby="hp-jftab-workplace" data-hp-panel="workplace">
				<?php
				$this->render_workplace_section( $v );
				$this->render_location_section( $v, $hide, $post->ID );
				?>
			</div>
			<div class="vakanssi-jf__panel vakanssi-hidden" role="tabpanel" id="hp-jfpanel-comp" aria-labelledby="hp-jftab-comp" data-hp-panel="comp">
				<?php $this->render_compensation_section( $v, $mode, $hide ); ?>
			</div>
			<div class="vakanssi-jf__panel vakanssi-hidden" role="tabpanel" id="hp-jfpanel-app" aria-labelledby="hp-jftab-app" data-hp-panel="app">
				<?php
				$this->render_employment_section( $v );
				$this->render_application_section( $v );

				/**
				 * Fires at the end of the "Employment & application" tab panel, still
				 * inside the same `<form>` as the rest of the job meta box. Lets
				 * extensions add their own section to this tab instead of
				 * registering a detached meta box. A no-op with no listeners attached.
				 *
				 * @param \WP_Post $post Current job post.
				 */
				do_action( 'vakanssi/jobs/app_tab', $post );
				?>
			</div>
			<?php
			// Intake owns the tracked link (its form reads the tags), so the
			// control is there only while that module is on.
			if ( vakanssi_module_active( 'intake' ) && LinkedInLink::available( $post ) ) :
				?>
				<div class="vakanssi-jf__share">
					<p><?php echo wp_kses_post( LinkedInLink::control( $post, 'button' ) ); ?></p>
					<p class="description"><?php esc_html_e( 'Paste this link into your LinkedIn post. Applicants who arrive through it are marked as coming from LinkedIn.', 'vakanssi' ); ?></p>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Hand the readiness script (job-editor.js) the post-level eligibility
	 * snapshot + its UI strings. Attached inline before the already-enqueued
	 * editor script; the checklist is built client-side from these plus the
	 * live meta-box field values.
	 *
	 * @param array<string, bool> $snapshot Post-level checks at page load.
	 * @return void
	 */
	private function localize_readiness( array $snapshot ) {
		$data = array(
			'snapshot' => $snapshot,
			// The numbers the client-side rules need, from the server's
			// constants rather than copied into the script.
			'rules'    => array(
				'minDescription' => JobEligibility::MIN_DESCRIPTION,
				// The site's UTC offset right now, in seconds, so the closing
				// date row works out today's date in the site's time zone
				// (as JobEligibility::is_expired() does), not the browser's.
				'siteUtcOffset'  => (int) wp_timezone()->getOffset( new \DateTimeImmutable( 'now' ) ),
			),
			'i18n'     => array(
				'title'            => __( 'Google for Jobs readiness', 'vakanssi' ),
				'eligible'         => __( 'Eligible', 'vakanssi' ),
				'eligibleSub'      => __( 'Structured data will publish for this job.', 'vakanssi' ),
				'withheld'         => __( 'Not eligible yet', 'vakanssi' ),
				'showChecks'       => __( 'Show checks', 'vakanssi' ),
				/* translators: 1: number of completed required checks, 2: total required checks. */
				'progress'         => __( '%1$s of %2$s done', 'vakanssi' ),
				'titleTitle'       => __( 'Job title', 'vakanssi' ),
				'titleOk'          => __( 'Added', 'vakanssi' ),
				'titleTodo'        => __( 'Add a title', 'vakanssi' ),
				'descTitle'        => __( 'Job description', 'vakanssi' ),
				'descOk'           => __( 'Added', 'vakanssi' ),
				'descTodo'         => sprintf(
					/* translators: %s: minimum number of characters a description needs. */
					__( 'Add at least %s characters', 'vakanssi' ),
					number_format_i18n( JobEligibility::MIN_DESCRIPTION )
				),
				'locTitle'         => __( 'Location', 'vakanssi' ),
				'locOk'            => __( 'Set', 'vakanssi' ),
				'locTodoCountries' => __( 'Add at least one eligible country', 'vakanssi' ),
				'locTodoCountry'   => __( 'Add the country', 'vakanssi' ),
				'locTodoCity'      => __( 'Add the city', 'vakanssi' ),
				'locTodoBoth'      => __( 'Add the country and city', 'vakanssi' ),
				'applyTitle'       => __( 'How to apply', 'vakanssi' ),
				'applyOk'          => __( 'Ready', 'vakanssi' ),
				'applyTodo'        => __( 'Add an apply URL, or enable the built-in form', 'vakanssi' ),
				'salTitle'         => __( 'Salary details', 'vakanssi' ),
				'salOk'            => __( 'Currency & amounts valid', 'vakanssi' ),
				'salTodo'          => __( 'Set a currency and valid amounts', 'vakanssi' ),
				'salHidden'        => __( 'Hidden (optional)', 'vakanssi' ),
				'closeTitle'       => __( 'Closing date', 'vakanssi' ),
				'closeOk'          => __( 'In the future', 'vakanssi' ),
				'closeTodo'        => __( 'This job has expired, update it', 'vakanssi' ),
				'pubTitle'         => __( 'Published', 'vakanssi' ),
				'pubTodo'          => __( 'Publish the job', 'vakanssi' ),
				'pwTitle'          => __( 'No password', 'vakanssi' ),
				'pwTodo'           => __( 'Remove it; a protected job is kept off your careers page', 'vakanssi' ),
			),
		);
		wp_add_inline_script(
			'vakanssi-job-editor',
			// JSON_HEX_TAG: the snapshot carries the job's decoded text, and a
			// literal `<!--` or `<script` in it would otherwise steer the HTML
			// parser out of this inline script (core escapes that itself only
			// from WordPress 7.1; the plugin supports 6.6).
			'window.vakanssiJobEditor = ' . wp_json_encode( $data, JSON_HEX_TAG ) . ';',
			'before'
		);
	}

	/**
	 * Section 1: workplace type.
	 *
	 * @param array<string, mixed> $v Structured job model.
	 * @return void
	 */
	private function render_workplace_section( array $v ) {
		?>
		<fieldset class="vakanssi-jf__section">
			<legend><?php esc_html_e( 'Workplace', 'vakanssi' ); ?></legend>
			<div class="vakanssi-jf__grid">
				<p class="full">
					<label for="vakanssi_workplace"><?php esc_html_e( 'Workplace type', 'vakanssi' ); ?></label>
					<select id="vakanssi_workplace" name="vakanssi_workplace">
						<?php foreach ( self::workplace_types() as $k => $l ) : ?>
							<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $v['workplace'], $k ); ?>><?php echo esc_html( $l ); ?></option>
						<?php endforeach; ?>
					</select>
					<span class="description"><?php esc_html_e( 'Determines which location details Google for Jobs requires below.', 'vakanssi' ); ?></span>
				</p>
			</div>
		</fieldset>
		<?php
	}

	/**
	 * Section 2: location (term picker, display label, physical address,
	 * remote countries).
	 *
	 * The Location picker (`vakanssi_location_term`) is always visible and
	 * backed by the {@see JobTaxonomies::LOCATION} taxonomy — it is the
	 * primary way to assign a job's location, replacing the block-editor
	 * sidebar taxonomy panel (see JobTaxonomies::register_taxonomies() for
	 * why that panel is now off). Picking an existing term writes both the
	 * term assignment AND the locality meta in one save (see
	 * {@see LocationTermSync::sync()}); "+ Add a new location…" reveals the
	 * legacy free-text `vakanssi_locality` input, which also still works
	 * with no JS at all (find-or-create on save).
	 *
	 * @param array<string, mixed> $v       Structured job model.
	 * @param callable             $hide    ( $current, $shown_when ) => '' | ' vakanssi-hidden'.
	 * @param int                  $post_id Current job post id (for the term picker's pre-selected option).
	 * @return void
	 */
	private function render_location_section( array $v, callable $hide, $post_id ) {
		$workplace = $v['workplace'];
		$job_terms = wp_get_object_terms( $post_id, JobTaxonomies::LOCATION );
		if ( is_wp_error( $job_terms ) ) {
			$job_terms = array();
		}

		$terms = get_terms(
			array(
				'taxonomy'   => JobTaxonomies::LOCATION,
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		if ( is_wp_error( $terms ) ) {
			$terms = array();
		}

		$stored_city = TermNames::plain_text( get_post_meta( $post_id, self::META_LOCALITY, true ) );
		$picked      = self::preselected_location(
			$stored_city,
			TermNames::plain_text( get_post_meta( $post_id, self::META_DISPLAY_LABEL, true ) ),
			$workplace,
			$job_terms,
			$terms
		);

		// The add-new-location wrapper (D1/D2 convention: hidden inputs are
		// never disabled and still submit) shows only when "+ Add a new
		// location…" is the pick, and only then holds the saved city: the save
		// reads the typed name for that pick alone.
		$new_location_hidden = LocationTermSync::NEW_TERM_VALUE === $picked ? '' : ' vakanssi-hidden';
		$new_location_text   = LocationTermSync::NEW_TERM_VALUE === $picked ? $stored_city : '';

		$has_full_address = '' !== $v['address']['street'] || '' !== $v['address']['region'] || '' !== $v['address']['postal'];
		?>
		<fieldset class="vakanssi-jf__section">
			<legend><?php esc_html_e( 'Location', 'vakanssi' ); ?></legend>
			<div class="vakanssi-jf__grid">
				<p class="full">
					<label for="vakanssi_location_term"><?php esc_html_e( 'Location', 'vakanssi' ); ?></label>
					<select id="vakanssi_location_term" name="vakanssi_location_term">
						<option value=""<?php selected( $picked, '' ); ?>><?php esc_html_e( 'Select or add below', 'vakanssi' ); ?></option>
						<?php foreach ( $terms as $term ) : ?>
							<?php $term_country = get_term_meta( $term->term_id, LocationTermSync::TERM_META_COUNTRY, true ); ?>
							<option
								value="<?php echo esc_attr( $term->term_id ); ?>"
								<?php echo $term_country ? ' data-country="' . esc_attr( $term_country ) . '"' : ''; ?>
								<?php selected( $picked, (string) $term->term_id ); ?>
							><?php echo esc_html( $term->name ); ?></option>
						<?php endforeach; ?>
						<option value="<?php echo esc_attr( LocationTermSync::NEW_TERM_VALUE ); ?>"<?php selected( $picked, LocationTermSync::NEW_TERM_VALUE ); ?>><?php esc_html_e( '+ Add a new location…', 'vakanssi' ); ?></option>
					</select>
					<input type="hidden" name="vakanssi_location_term_shown" value="<?php echo esc_attr( $picked ); ?>" />
				</p>

				<div class="full vakanssi-jf__new-location<?php echo esc_attr( $new_location_hidden ); ?>" data-hp-location="__new">
					<p class="full"><label for="vakanssi_locality"><?php esc_html_e( 'New location name', 'vakanssi' ); ?></label>
						<input type="text" id="vakanssi_locality" name="vakanssi_locality" maxlength="<?php echo esc_attr( (string) TermNames::MAX_LENGTH ); ?>" value="<?php echo esc_attr( $new_location_text ); ?>" placeholder="<?php esc_attr_e( 'e.g. Tel Aviv', 'vakanssi' ); ?>" /></p>
				</div>

				<p class="full">
					<label for="vakanssi_label"><?php esc_html_e( 'Display label (optional)', 'vakanssi' ); ?></label>
					<input type="text" id="vakanssi_label" name="vakanssi_label" value="<?php echo esc_attr( $v['display_label'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. Tel Aviv HQ', 'vakanssi' ); ?>" />
					<span class="description"><?php esc_html_e( 'Shown to candidates in place of the full address.', 'vakanssi' ); ?></span>
				</p>

				<div class="full vakanssi-jf__address-group<?php echo esc_attr( $hide( $workplace, array( 'onsite', 'hybrid' ) ) ); ?>" data-hp-workplace="onsite hybrid">
					<div class="vakanssi-jf__grid">
						<p><label for="vakanssi_country"><?php esc_html_e( 'Country', 'vakanssi' ); ?></label>
							<select id="vakanssi_country" name="vakanssi_country">
								<option value=""><?php esc_html_e( 'Select', 'vakanssi' ); ?></option>
								<?php
								$countries = Iso::countries();
								$current   = $v['address']['country'];
								if ( '' !== $current && ! isset( $countries[ $current ] ) ) {
									printf( '<option value="%1$s" selected>%1$s</option>', esc_attr( $current ) );
								}
								foreach ( $countries as $code => $name ) :
									?>
									<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $current, $code ); ?>><?php echo esc_html( $name ); ?></option>
								<?php endforeach; ?>
							</select></p>
						<p class="full description"><?php esc_html_e( 'City and country are required for Google for Jobs eligibility (unless the job is fully remote).', 'vakanssi' ); ?></p>

						<details class="full vakanssi-jf__full-address"<?php echo $has_full_address ? ' open' : ''; ?>>
							<summary><?php esc_html_e( 'Full address (optional; improves Google matching for onsite roles)', 'vakanssi' ); ?></summary>
							<div class="vakanssi-jf__grid">
								<p><label for="vakanssi_street"><?php esc_html_e( 'Street address', 'vakanssi' ); ?></label>
									<input type="text" id="vakanssi_street" name="vakanssi_street" value="<?php echo esc_attr( $v['address']['street'] ); ?>" /></p>
								<p><label for="vakanssi_region"><?php esc_html_e( 'Region / state', 'vakanssi' ); ?></label>
									<input type="text" id="vakanssi_region" name="vakanssi_region" value="<?php echo esc_attr( $v['address']['region'] ); ?>" /></p>
								<p><label for="vakanssi_postal"><?php esc_html_e( 'Postal code', 'vakanssi' ); ?></label>
									<input type="text" id="vakanssi_postal" name="vakanssi_postal" value="<?php echo esc_attr( $v['address']['postal'] ); ?>" /></p>
							</div>
						</details>
					</div>
				</div>

				<div class="full vakanssi-jf__remote-group<?php echo esc_attr( $hide( $workplace, array( 'remote' ) ) ); ?>" data-hp-workplace="remote">
					<div class="vakanssi-jf__grid">
						<p class="full"><label for="vakanssi_remote_countries"><?php esc_html_e( 'Eligible countries (remote)', 'vakanssi' ); ?></label>
							<input type="text" id="vakanssi_remote_countries" name="vakanssi_remote_countries" value="<?php echo esc_attr( implode( ', ', $v['remote_countries'] ) ); ?>" placeholder="IL, US" />
							<span class="description"><?php esc_html_e( 'Comma-separated ISO country codes. At least one is required for remote jobs.', 'vakanssi' ); ?></span></p>
					</div>
				</div>
			</div>
		</fieldset>
		<?php
	}

	/**
	 * Which Location picker option a job's editor opens on.
	 *
	 * The picker must open on the job's own city, because an unchanged save
	 * keeps whatever it shows. Up to 1.2.4 it opened on the job's first term
	 * by name, so a no-op save of a job with several locations (imports, bulk
	 * edit) moved its city to that term and dropped the rest.
	 *
	 *  - A saved city opens on the job's term that names it, else any term
	 *    that names it, else on "+ Add a new location…" with the city typed
	 *    in (a city with no term yet, such as one an older import wrote).
	 *  - No saved city, or one that cannot be a term: a remote job opens empty (its save assigns "Remote"
	 *    and keeps the city empty); otherwise the job's term named by the
	 *    display label, else its first term, else, on a site with no
	 *    locations at all, "+ Add a new location…" so the name field shows.
	 *
	 * @param string     $city      Saved city, plain text.
	 * @param string     $label     Saved display label, plain text.
	 * @param string     $workplace Saved workplace.
	 * @param \WP_Term[] $job_terms The job's location terms.
	 * @param \WP_Term[] $terms     Every location term.
	 * @return string Term id, LocationTermSync::NEW_TERM_VALUE, or ''.
	 */
	public static function preselected_location( $city, $label, $workplace, array $job_terms, array $terms ) {
		// A saved city that cannot be a term (only invisible characters, only
		// symbols) counts as no city: opening on "+ Add a new location…" with
		// it typed in made a no-op save refuse the name and clear every term.
		$key = TermNames::key( $city );
		if ( '' !== $key ) {
			foreach ( array( $job_terms, $terms ) as $pool ) {
				foreach ( $pool as $term ) {
					if ( TermNames::key( $term->name ) === $key ) {
						return (string) $term->term_id;
					}
				}
			}

			return LocationTermSync::NEW_TERM_VALUE;
		}

		if ( 'remote' === $workplace ) {
			return '';
		}

		$label_key = TermNames::key( $label );
		foreach ( $job_terms as $term ) {
			if ( '' !== $label_key && TermNames::key( $term->name ) === $label_key ) {
				return (string) $term->term_id;
			}
		}
		if ( array() !== $job_terms ) {
			return (string) reset( $job_terms )->term_id;
		}

		return array() === $terms ? LocationTermSync::NEW_TERM_VALUE : '';
	}

	/**
	 * Section 3: compensation.
	 *
	 * @param array<string, mixed> $v    Structured job model.
	 * @param string               $mode Saved salary mode.
	 * @param callable             $hide ( $current, $shown_when ) => '' | ' vakanssi-hidden'.
	 * @return void
	 */
	private function render_compensation_section( array $v, $mode, callable $hide ) {
		$min_label = 'range' === $mode
			? __( 'Minimum', 'vakanssi' )
			: __( 'Amount', 'vakanssi' );
		?>
		<fieldset class="vakanssi-jf__section">
			<legend><?php esc_html_e( 'Compensation', 'vakanssi' ); ?></legend>
			<div class="vakanssi-jf__grid">
				<p class="full">
					<label for="vakanssi_salary_mode"><?php esc_html_e( 'Salary display', 'vakanssi' ); ?></label>
					<select id="vakanssi_salary_mode" name="vakanssi_salary_mode">
						<?php foreach ( self::salary_modes() as $k => $l ) : ?>
							<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $mode, $k ); ?>><?php echo esc_html( $l ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>

				<div class="full vakanssi-jf__grid vakanssi-jf__salary-group<?php echo esc_attr( $hide( $mode, array( 'exact', 'range' ) ) ); ?>" data-hp-salary="exact range">
					<p><label for="vakanssi_salary_unit"><?php esc_html_e( 'Period', 'vakanssi' ); ?></label>
						<select id="vakanssi_salary_unit" name="vakanssi_salary_unit">
							<?php foreach ( self::salary_units() as $k => $l ) : ?>
								<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $v['salary']['unit'], $k ); ?>><?php echo esc_html( $l ); ?></option>
							<?php endforeach; ?>
						</select></p>
					<p><label for="vakanssi_salary_min" data-label-exact="<?php esc_attr_e( 'Amount', 'vakanssi' ); ?>" data-label-range="<?php esc_attr_e( 'Minimum', 'vakanssi' ); ?>"><?php echo esc_html( $min_label ); ?></label>
						<input type="text" inputmode="decimal" id="vakanssi_salary_min" name="vakanssi_salary_min" value="<?php echo esc_attr( $v['salary']['min'] ); ?>" /></p>
					<p><label for="vakanssi_salary_currency"><?php esc_html_e( 'Currency', 'vakanssi' ); ?></label>
						<select id="vakanssi_salary_currency" name="vakanssi_salary_currency">
							<option value=""><?php esc_html_e( 'Select', 'vakanssi' ); ?></option>
							<?php
							$currencies  = Iso::currencies();
							$cur_current = $v['salary']['currency'];
							if ( '' !== $cur_current && ! isset( $currencies[ $cur_current ] ) ) {
								printf( '<option value="%1$s" selected>%1$s</option>', esc_attr( $cur_current ) );
							}
							foreach ( $currencies as $code => $label ) :
								?>
								<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $cur_current, $code ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select></p>
					<p class="vakanssi-jf__max-group<?php echo esc_attr( $hide( $mode, array( 'range' ) ) ); ?>" data-hp-salary="range">
						<label for="vakanssi_salary_max"><?php esc_html_e( 'Maximum', 'vakanssi' ); ?></label>
						<input type="text" inputmode="decimal" id="vakanssi_salary_max" name="vakanssi_salary_max" value="<?php echo esc_attr( $v['salary']['max'] ); ?>" /></p>
				</div>
			</div>
		</fieldset>
		<?php
	}

	/**
	 * Section 4: employment type(s).
	 *
	 * @param array<string, mixed> $v Structured job model.
	 * @return void
	 */
	private function render_employment_section( array $v ) {
		?>
		<fieldset class="vakanssi-jf__section">
			<legend><?php esc_html_e( 'Employment type(s)', 'vakanssi' ); ?></legend>
			<div class="vakanssi-emp">
				<?php foreach ( self::employment_types() as $k => $l ) : ?>
					<label><input type="checkbox" name="vakanssi_employment[]" value="<?php echo esc_attr( $k ); ?>" <?php checked( in_array( $k, $v['employment_types'], true ) ); ?> /> <?php echo esc_html( $l ); ?></label>
				<?php endforeach; ?>
			</div>
		</fieldset>
		<?php
	}

	/**
	 * Section 5: application (closing date, apply URL, notification email).
	 *
	 * @param array<string, mixed> $v Structured job model.
	 * @return void
	 */
	private function render_application_section( array $v ) {
		?>
		<fieldset class="vakanssi-jf__section">
			<legend><?php esc_html_e( 'Application', 'vakanssi' ); ?></legend>
			<div class="vakanssi-jf__grid">
				<p><label for="vakanssi_valid_through"><?php esc_html_e( 'Closing date', 'vakanssi' ); ?></label>
					<input type="date" id="vakanssi_valid_through" name="vakanssi_valid_through" value="<?php echo esc_attr( $v['valid_through'] ); ?>" />
					<span class="description"><?php esc_html_e( 'The job stops being eligible for Google for Jobs after this date.', 'vakanssi' ); ?></span></p>
				<p><label for="vakanssi_apply_url"><?php esc_html_e( 'External apply URL (optional)', 'vakanssi' ); ?></label>
					<input type="url" id="vakanssi_apply_url" name="vakanssi_apply_url" value="<?php echo esc_attr( $v['apply_url'] ); ?>" placeholder="https://" />
					<span class="description"><?php esc_html_e( 'Leave blank to take applications through the built-in form on the job page.', 'vakanssi' ); ?></span></p>
				<p class="full"><label for="vakanssi_notify_email"><?php esc_html_e( 'Notification email (optional)', 'vakanssi' ); ?></label>
					<input type="email" id="vakanssi_notify_email" name="vakanssi_notify_email" value="<?php echo esc_attr( $v['notify_email'] ); ?>" placeholder="<?php esc_attr_e( 'Defaults to the global notification address', 'vakanssi' ); ?>" />
					<span class="description"><?php esc_html_e( 'New applications for this job are announced to this address.', 'vakanssi' ); ?></span></p>
			</div>
		</fieldset>
		<?php
	}

	/**
	 * Render the Google-for-Jobs eligibility panel.
	 *
	 * @param array{eligible: bool, missing: array<int, string>} $eligibility Result.
	 * @return void
	 */
	private function render_eligibility_panel( array $eligibility ) {
		if ( $eligibility['eligible'] ) {
			echo '<div class="vakanssi-elig"><strong>' . esc_html__( 'Google for Jobs: eligible', 'vakanssi' ) . '</strong> '
				. esc_html__( 'Structured data will be published for this job.', 'vakanssi' ) . '</div>';
			return;
		}

		echo '<div class="vakanssi-elig vakanssi-elig--bad"><strong>'
			. esc_html__( 'Google for Jobs: not eligible yet. Fix these:', 'vakanssi' ) . '</strong><ul>';
		foreach ( $eligibility['missing'] as $reason ) {
			echo '<li>' . esc_html( $reason ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Persist the meta box on save.
	 *
	 * @param int      $post_id Post id.
	 * @param \WP_Post $post    Post object.
	 * @return void
	 */
	public function save( $post_id, $post ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $post is part of the save_post hook signature.
		if ( ! isset( $_POST['vakanssi_job_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['vakanssi_job_nonce'] ) ), 'vakanssi_save_job' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( Capabilities::MANAGE_JOBS ) ) {
			return;
		}

		// Every plain-text field this box posts, read by name, unslashed once and
		// passed through sanitize_text_field(). The typed sanitisers below narrow
		// further but never unslash again. The Apply URL and the notification
		// address are read on their own below: sanitize_text_field() deletes
		// `%xx` sequences, which a URL or an address can legitimately contain.
		$in = array();
		foreach ( self::POSTED_FIELDS as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified at the top of save().
			$in[ $key ] = isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		}

		$workplace = $this->sanitize_workplace( $in['vakanssi_workplace'] );
		update_post_meta( $post_id, self::META_WORKPLACE, $workplace );
		// update_post_meta() unslashes what it is given, so free text is
		// re-slashed for the write or a typed backslash is lost.
		update_post_meta( $post_id, self::META_DISPLAY_LABEL, wp_slash( $in['vakanssi_label'] ) );
		update_post_meta( $post_id, self::META_STREET, wp_slash( $in['vakanssi_street'] ) );
		update_post_meta( $post_id, self::META_REGION, wp_slash( $in['vakanssi_region'] ) );
		update_post_meta( $post_id, self::META_POSTAL, wp_slash( $in['vakanssi_postal'] ) );
		$country = $this->sanitize_country( $in['vakanssi_country'] );
		update_post_meta( $post_id, self::META_COUNTRY, $country );

		// Location picker <-> locality meta sync. Runs after the country meta
		// write above because an existing-term pick may fill an empty country
		// from the term's own country meta (LocationTermSync::sync() updates
		// META_COUNTRY itself in that case, via the by-reference $country).
		$location_term = $this->sanitize_location_term( $in['vakanssi_location_term'] );
		// What the picker opened on. Absent only from a form rendered before
		// 1.2.5, which keeps the old reading of the typed name.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified at the top of save().
		$shown    = isset( $_POST['vakanssi_location_term_shown'] ) && is_scalar( $_POST['vakanssi_location_term_shown'] ) ? $this->sanitize_location_term( sanitize_text_field( wp_unslash( $_POST['vakanssi_location_term_shown'] ) ) ) : null;
		$locality = ( new LocationTermSync() )->sync( $post_id, $location_term, $in['vakanssi_locality'], $workplace, $country, $shown );
		// sync() has already put the job on the matching term; the quiet write
		// keeps LocationTermSync's own meta hooks from moving it again.
		LocationTermSync::quietly(
			static function () use ( $post_id, $locality ) {
				update_post_meta( $post_id, self::META_LOCALITY, wp_slash( sanitize_text_field( (string) $locality ) ) );
			}
		);

		update_post_meta( $post_id, self::META_REMOTE_COUNTRIES, $this->sanitize_country_list( $in['vakanssi_remote_countries'] ) );
		update_post_meta( $post_id, self::META_SALARY_MODE, $this->sanitize_salary_mode( $in['vakanssi_salary_mode'] ) );
		update_post_meta( $post_id, self::META_SALARY_MIN, $this->sanitize_decimal( $in['vakanssi_salary_min'] ) );
		update_post_meta( $post_id, self::META_SALARY_MAX, $this->sanitize_decimal( $in['vakanssi_salary_max'] ) );
		update_post_meta( $post_id, self::META_SALARY_CURRENCY, $this->sanitize_currency( $in['vakanssi_salary_currency'] ) );
		update_post_meta( $post_id, self::META_SALARY_UNIT, $this->sanitize_unit( $in['vakanssi_salary_unit'] ) );

		// Each posted value is one checked employment-type checkbox, never
		// multi-line, so a coarse sanitize_text_field() pass ahead of
		// sanitize_employment_list()'s allowlist intersection below is safe.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by wp_verify_nonce( 'vakanssi_save_job' ) above.
		$employment = isset( $_POST['vakanssi_employment'] ) ? map_deep( wp_unslash( $_POST['vakanssi_employment'] ), 'sanitize_text_field' ) : array();
		update_post_meta( $post_id, self::META_EMPLOYMENT, $this->sanitize_employment_list( $employment ) );

		update_post_meta( $post_id, self::META_VALID_THROUGH, $this->sanitize_date( $in['vakanssi_valid_through'] ) );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified at the top of save().
		$apply_url = isset( $_POST['vakanssi_apply_url'] ) && is_scalar( $_POST['vakanssi_apply_url'] ) ? esc_url_raw( wp_unslash( $_POST['vakanssi_apply_url'] ) ) : '';
		update_post_meta( $post_id, self::META_APPLY_URL, $apply_url );

		// Validated rather than sanitised: this address receives every application
		// for this job, and an address sanitisation had to rewrite is a typo, not
		// the one the admin meant. An invalid entry clears the override so the job
		// falls back to the global notification address instead of mailing a
		// stranger.
		$notify_text  = isset( $_POST['vakanssi_notify_email'] ) && is_scalar( $_POST['vakanssi_notify_email'] ) ? sanitize_text_field( wp_unslash( $_POST['vakanssi_notify_email'] ) ) : '';
		$notify_email = isset( $_POST['vakanssi_notify_email'] ) && is_scalar( $_POST['vakanssi_notify_email'] ) ? sanitize_email( wp_unslash( $_POST['vakanssi_notify_email'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$notify = EmailInput::agreed_or_blank( $notify_text, $notify_email );
		update_post_meta( $post_id, self::META_NOTIFY_EMAIL, null === $notify ? '' : $notify );
	}

	/**
	 * Read the normalised job model.
	 *
	 * @param int $post_id Post id.
	 * @return array<string, mixed>
	 */
	public function get( $post_id ) {
		$min = $this->sanitize_decimal( get_post_meta( $post_id, self::META_SALARY_MIN, true ) );
		$max = $this->sanitize_decimal( get_post_meta( $post_id, self::META_SALARY_MAX, true ) );

		return array(
			'workplace'        => $this->sanitize_workplace( get_post_meta( $post_id, self::META_WORKPLACE, true ) ),
			'display_label'    => (string) get_post_meta( $post_id, self::META_DISPLAY_LABEL, true ),
			'address'          => array(
				'street'   => (string) get_post_meta( $post_id, self::META_STREET, true ),
				'locality' => $this->locality( $post_id ),
				'region'   => (string) get_post_meta( $post_id, self::META_REGION, true ),
				'postal'   => (string) get_post_meta( $post_id, self::META_POSTAL, true ),
				'country'  => (string) get_post_meta( $post_id, self::META_COUNTRY, true ),
			),
			'remote_countries' => $this->remote_countries( $post_id ),
			'salary'           => array(
				'mode'     => $this->salary_mode( $post_id, $min, $max ),
				'min'      => $min,
				'max'      => $max,
				'currency' => (string) get_post_meta( $post_id, self::META_SALARY_CURRENCY, true ),
				'unit'     => $this->sanitize_unit( get_post_meta( $post_id, self::META_SALARY_UNIT, true ) ),
			),
			'employment_types' => $this->employment_list( $post_id ),
			'valid_through'    => $this->closing_date( $post_id ),
			'apply_url'        => (string) get_post_meta( $post_id, self::META_APPLY_URL, true ),
			'identifier'       => (string) get_post_meta( $post_id, self::META_IDENTIFIER, true ),
			'notify_email'     => (string) get_post_meta( $post_id, self::META_NOTIFY_EMAIL, true ),
		);
	}

	/**
	 * Locality, falling back to the display label for legacy 0.1.0 jobs.
	 *
	 * Returned as plain text: up to 1.2.4 a picked location copied the term's
	 * HTML-encoded name into the city ("Haifa &amp; Krayot"), and importers
	 * copy term names into the label. Decoded here, once, with tags removed
	 * (TermNames::plain_text()), so JobPosting JSON and every escaped HTML
	 * output show "&" on sites that stored either, and never markup.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	private function locality( $post_id ) {
		$locality = (string) get_post_meta( $post_id, self::META_LOCALITY, true );
		if ( '' === $locality ) {
			$locality = (string) get_post_meta( $post_id, self::META_DISPLAY_LABEL, true );
		}

		return TermNames::plain_text( $locality );
	}

	/**
	 * Remote eligible-country codes as an array.
	 *
	 * @param int $post_id Post id.
	 * @return string[]
	 */
	private function remote_countries( $post_id ) {
		$raw = (string) get_post_meta( $post_id, self::META_REMOTE_COUNTRIES, true );
		if ( '' === $raw ) {
			return array();
		}

		return array_values( array_filter( array_map( 'trim', explode( ',', $raw ) ) ) );
	}

	/**
	 * Employment types as an array, falling back to the legacy single value.
	 *
	 * @param int $post_id Post id.
	 * @return string[]
	 */
	private function employment_list( $post_id ) {
		$raw = (string) get_post_meta( $post_id, self::META_EMPLOYMENT, true );
		if ( '' === $raw ) {
			$legacy = (string) get_post_meta( $post_id, self::META_EMPLOYMENT_LEGACY, true );
			$raw    = $legacy;
		}
		if ( '' === $raw ) {
			return array();
		}

		$allowed = self::employment_types();

		return array_values(
			array_filter(
				array_map( 'trim', explode( ',', $raw ) ),
				static function ( $v ) use ( $allowed ) {
					return isset( $allowed[ $v ] );
				}
			)
		);
	}

	/**
	 * Resolve the salary mode, inferring from legacy min/max when unset.
	 *
	 * @param int         $post_id Post id.
	 * @param string|null $min     Sanitised min.
	 * @param string|null $max     Sanitised max.
	 * @return string
	 */
	private function salary_mode( $post_id, $min, $max ) {
		$mode = (string) get_post_meta( $post_id, self::META_SALARY_MODE, true );
		if ( isset( self::salary_modes()[ $mode ] ) ) {
			return $mode;
		}

		// Legacy inference for 0.1.0 jobs created before the mode existed.
		// Note: sanitize_decimal() returns '' (not null) for an unset amount, so
		// test for a non-empty string — otherwise a job with NO salary would be
		// mis-inferred as 'exact' and wrongly flagged salary-invalid (excluding it
		// from Google for Jobs).
		if ( '' !== (string) $min && '' !== (string) $max && (float) $max > (float) $min ) {
			return 'range';
		}
		if ( '' !== (string) $min ) {
			return 'exact';
		}

		return 'hidden';
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Sanitisers (used for both REST and the classic save path)             */
	/* --------------------------------------------------------------------- */

	/**
	 * @param mixed $v Value.
	 * @return string
	 */
	public function sanitize_workplace( $v ) {
		$v = is_string( $v ) ? $v : '';
		return isset( self::workplace_types()[ $v ] ) ? $v : 'onsite';
	}

	/**
	 * @param mixed $v Value.
	 * @return string
	 */
	public function sanitize_salary_mode( $v ) {
		$v = is_string( $v ) ? $v : '';
		return isset( self::salary_modes()[ $v ] ) ? $v : 'hidden';
	}

	/**
	 * @param mixed $v Value.
	 * @return string
	 */
	public function sanitize_unit( $v ) {
		$v = is_string( $v ) ? $v : '';
		return isset( self::salary_units()[ $v ] ) ? $v : 'YEAR';
	}

	/**
	 * A 2-letter uppercase ISO country code, or ''.
	 *
	 * @param mixed $v Value.
	 * @return string
	 */
	public function sanitize_country( $v ) {
		$v = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $v ) );
		return strlen( $v ) === 2 ? $v : '';
	}

	/**
	 * The posted `vakanssi_location_term` value: a positive integer term id
	 * (as a numeric string), the literal `__new` sentinel, or ''.
	 *
	 * @param mixed $v Value.
	 * @return string
	 */
	public function sanitize_location_term( $v ) {
		$v = trim( (string) $v );
		if ( LocationTermSync::NEW_TERM_VALUE === $v ) {
			return $v;
		}
		$id = absint( $v );
		return $id > 0 ? (string) $id : '';
	}

	/**
	 * A comma-separated list of ISO country codes.
	 *
	 * @param mixed $v Value (string or array).
	 * @return string
	 */
	public function sanitize_country_list( $v ) {
		$items = is_array( $v ) ? $v : explode( ',', (string) $v );
		$codes = array();
		foreach ( $items as $item ) {
			$code = $this->sanitize_country( $item );
			if ( '' !== $code ) {
				$codes[ $code ] = true;
			}
		}
		return implode( ',', array_keys( $codes ) );
	}

	/**
	 * An ISO 4217 currency code (3 letters), or ''.
	 *
	 * @param mixed $v Value.
	 * @return string
	 */
	public function sanitize_currency( $v ) {
		$v = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $v ) );
		return strlen( $v ) === 3 ? $v : '';
	}

	/**
	 * A non-negative decimal string, or '' when empty/invalid.
	 *
	 * IMPORTANT — this must REJECT, never "clean up", input that holds more
	 * than one number. The old implementation removed every non-digit and
	 * kept whatever was left, so the free-text salary "50000-70000" (a
	 * perfectly ordinary WP Job Manager `_job_salary` value) became the single
	 * number 5000070000 and was published as "USD 5,000,070,000 per year".
	 * A single number with currency noise or thousands separators — "$60,000",
	 * "65000 EUR", "60 000" — is still accepted, because that is unambiguous.
	 * Callers that want to understand "A - B" should use
	 * {@see self::parse_salary_amount()} instead.
	 *
	 * @param mixed $v Value.
	 * @return string
	 */
	public function sanitize_decimal( $v ) {
		return self::normalize_number( (string) $v );
	}

	/**
	 * Reduce one free-text amount to a canonical decimal string, or '' when it
	 * is not a single unambiguous number.
	 *
	 * Accepts currency symbols/codes and whitespace or comma thousands
	 * grouping around ONE number. Anything else (two numbers, prose, a
	 * malformed grouping) is rejected.
	 *
	 * Dot grouping ("45.000") is read only when `$dot_grouping` is true: for
	 * free text arriving from an import. Never for a stored value or the job
	 * editor's field, which hold this method's own canonical output: "12.125"
	 * stored for a three-decimal amount would come back as 12125.
	 *
	 * @param string $raw          Raw amount.
	 * @param bool   $dot_grouping Whether "45.000" means forty-five thousand.
	 * @return string Canonical decimal string, or ''.
	 */
	private static function normalize_number( $raw, $dot_grouping = false ) {
		$v = trim( (string) $raw );
		if ( '' === $v ) {
			return '';
		}

		// Strip decoration only from the ENDS — a leading currency symbol, a
		// trailing ISO code or unit ("$60,000", "65000 EUR"). Decoration is
		// never removed from the middle: that is exactly how "50000 to 70000"
		// used to collapse into the single number 5000070000.
		$v = preg_replace( '/^[^0-9]+/u', '', $v );

		// A k/K attached directly to the LAST digit is the thousands shorthand
		// ("$50k", "80K", "1.5k") — a magnitude suffix, not decoration. The
		// end-strip below used to eat it, silently importing "$50k" as the
		// salary 50. Consume it here and multiply after the number validates.
		$multiplier = 1;
		if ( 1 === preg_match( '/^(.*\d)[kK](?=$|[^0-9])/u', $v, $k ) ) {
			$multiplier = 1000;
			$v          = $k[1];
		}

		$v = preg_replace( '/[^0-9]+$/u', '', $v );
		if ( '' === $v ) {
			return '';
		}

		// What is left must be one number, optionally with whitespace or comma
		// thousands grouping. Any other character between the digits (a dash,
		// a word, a slash) means this is not a single amount — reject it.
		if ( 1 !== preg_match( '/^[0-9.,\s]+$/', $v ) ) {
			return '';
		}
		$v = preg_replace( '/\s+/', '', $v );

		// Comma thousands grouping ("60,000", "1,250.75") — unambiguous.
		if ( 1 === preg_match( '/^\d{1,3}(?:,\d{3})+(?:\.\d+)?$/', $v ) ) {
			$v = str_replace( ',', '', $v );
		} elseif ( $dot_grouping && 1 === $multiplier && 1 === preg_match( '/^[1-9]\d{0,2}(?:\.\d{3})+(?:,\d{1,2})?$/', $v ) ) {
			// Dot thousands grouping, as most of Europe writes it ("45.000",
			// "1.250.000", "45.000,50"); a comma after the groups is the
			// decimal. "€45.000" used to import as the salary 45. Not with a
			// k suffix ("1.500k" is 1,500) or a leading zero ("0.500").
			$v = str_replace( array( '.', ',' ), array( '', '.' ), $v );
		} elseif ( $dot_grouping && 1 === preg_match( '/^\d+,\d{1,2}$/', $v ) ) {
			// A decimal comma with no grouping ("45,50"). Three digits after a
			// lone comma stay grouping ("60,000"), handled above.
			$v = str_replace( ',', '.', $v );
		}

		if ( 1 !== preg_match( '/^\d+(?:\.\d+)?$/', $v ) ) {
			return '';
		}

		// Normalise (e.g. trailing zeros) without forcing decimals.
		return (string) ( ( 0 + $v ) * $multiplier );
	}

	/**
	 * Parse a free-text salary amount into this plugin's salary model.
	 *
	 * Job boards store salary as free text, and a range ("50000-70000") is
	 * ordinary real data — the plugin already supports ranges, so a range is
	 * mapped onto `range` mode rather than thrown away. A single amount maps
	 * to `exact`. Anything unusable ("Negotiable DOE") returns null so the
	 * caller can log it and skip the salary instead of storing a wrong number.
	 * Imported text may group thousands with dots ("€45.000", "45.000,50"),
	 * except in a currency written with three decimals (KWD, say), where
	 * "800.000" is 800.
	 *
	 * @param mixed  $raw      Raw free-text amount.
	 * @param string $currency ISO 4217 code of the amount, when known.
	 * @return array{mode:string, min:string, max:string}|null
	 */
	public static function parse_salary_amount( $raw, $currency = '' ) {
		$dots = ! in_array( strtoupper( (string) $currency ), self::THREE_DECIMAL_CURRENCIES, true );
		$v    = trim( (string) $raw );
		if ( '' === $v ) {
			return null;
		}

		// Normalise the range separators seen in real job-board data onto "-":
		// en/em/figure dashes, and the word "to" sitting between two numbers.
		$v = str_replace( array( "\xe2\x80\x93", "\xe2\x80\x94", "\xe2\x88\x92", "\xe2\x80\x92" ), '-', $v );
		$v = preg_replace( '/(\d)\s*(?:to|until)\s*(\d)/i', '$1-$2', $v );

		// Exactly two parts around a single "-" is a range; anything else must
		// resolve to one number or be rejected.
		if ( 1 === preg_match( '/^([^-]+)-([^-]+)$/', $v, $m ) ) {
			$min = self::normalize_number( $m[1], $dots );
			$max = self::normalize_number( $m[2], $dots );
			if ( '' === $min || '' === $max ) {
				return null;
			}
			if ( (float) $min > (float) $max ) {
				list( $min, $max ) = array( $max, $min );
			}
			if ( $min === $max ) {
				return array(
					'mode' => 'exact',
					'min'  => $min,
					'max'  => '',
				);
			}
			return array(
				'mode' => 'range',
				'min'  => $min,
				'max'  => $max,
			);
		}

		$exact = self::normalize_number( $v, $dots );
		if ( '' === $exact ) {
			return null;
		}

		return array(
			'mode' => 'exact',
			'min'  => $exact,
			'max'  => '',
		);
	}

	/**
	 * A comma-separated list of allowed employment types.
	 *
	 * @param mixed $v Value (array or string).
	 * @return string
	 */
	public function sanitize_employment_list( $v ) {
		$items   = is_array( $v ) ? $v : explode( ',', (string) $v );
		$allowed = self::employment_types();
		$out     = array();
		foreach ( $items as $item ) {
			$item = trim( (string) $item );
			if ( isset( $allowed[ $item ] ) ) {
				$out[ $item ] = true;
			}
		}
		return implode( ',', array_keys( $out ) );
	}

	/**
	 * Validate a Y-m-d date string, returning '' when invalid.
	 *
	 * @param mixed $v Raw value.
	 * @return string
	 */
	public function sanitize_date( $v ) {
		$v    = trim( (string) $v );
		$date = \DateTime::createFromFormat( 'Y-m-d', $v );
		return ( $date && $date->format( 'Y-m-d' ) === $v ) ? $v : '';
	}

	/**
	 * The UTC timestamp at end-of-day (site timezone) of a Y-m-d closing date.
	 *
	 * @param string $valid_through Y-m-d date, or ''.
	 * @return int|null Unix timestamp, or null when no date.
	 */
	public static function closing_timestamp( $valid_through ) {
		$valid_through = trim( (string) $valid_through );
		if ( '' === $valid_through ) {
			return null;
		}

		try {
			$dt = new \DateTime( $valid_through . ' 23:59:59', wp_timezone() );
		} catch ( \Exception $e ) {
			return null;
		}

		return $dt->getTimestamp();
	}
}
