<?php
/**
 * Google-for-Jobs JobPosting structured data.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Support\PlainText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Emits schema.org JobPosting JSON-LD on single job pages — but only when the
 * job is {@see JobEligibility eligible} (published, not password-protected, has a
 * real description, a valid location model, an apply path, valid salary, and is
 * not expired) and when Vakanssi is the configured schema owner.
 *
 * The schema is built from the SAME normalised model the visible job details use,
 * so markup and on-page content stay in sync (a Google policy requirement).
 */
class JobPostingSchema {

	/**
	 * Field reader.
	 *
	 * @var JobFields
	 */
	private $fields;

	/**
	 * Eligibility validator.
	 *
	 * @var JobEligibility
	 */
	private $eligibility;

	/**
	 * Constructor.
	 *
	 * @param JobFields           $fields      Field reader.
	 * @param JobEligibility|null $eligibility Validator (optional, for injection).
	 */
	public function __construct( JobFields $fields, ?JobEligibility $eligibility = null ) {
		$this->fields      = $fields;
		$this->eligibility = $eligibility ? $eligibility : new JobEligibility( $fields );
	}

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_head', array( $this, 'output' ), 20 );
	}

	/**
	 * Print the JSON-LD when the current job is eligible and we own the schema.
	 *
	 * @return void
	 */
	public function output() {
		if ( ! $this->should_output() ) {
			return;
		}

		$schema = $this->build( get_post() );
		if ( empty( $schema ) ) {
			return;
		}

		// JSON_HEX_TAG escapes `<` and `>` to < / >, so nothing in the
		// payload (the job description is raw post HTML, and import pipelines
		// fill it from untrusted files) can steer the HTML parser out of this
		// script element. Do not rely on json_encode's default `\/` escaping
		// alone: it blocks a literal `</script>` but not `<!--<script`, which
		// puts the tokenizer into the double-escaped state.
		//
		// Printed through core's inline-script API (wp_inline_script_attributes
		// applies, so a CSP plugin can add its nonce). Safe for JSON since
		// WordPress 6.6, the plugin's minimum: from 6.6 core wraps only
		// JavaScript types in CDATA comments, which would break JSON-LD.
		wp_print_inline_script_tag( wp_json_encode( $schema, JSON_HEX_TAG ), array( 'type' => 'application/ld+json' ) );
	}

	/**
	 * Whether schema should be printed for the current request.
	 *
	 * @return bool
	 */
	private function should_output() {
		if ( ! is_singular( JobPostType::POST_TYPE ) ) {
			return false;
		}
		if ( 'vakanssi' !== self::schema_owner() ) {
			return false;
		}
		if ( ! $this->eligibility->is_eligible( get_queried_object_id() ) ) {
			return false;
		}

		/**
		 * Filter whether the JobPosting schema is output.
		 *
		 * @param bool     $output Whether to output.
		 * @param \WP_Post $post   The job post.
		 */
		return (bool) apply_filters( 'vakanssi/jobs/output_schema', true, get_post() );
	}

	/**
	 * The configured schema owner: `vakanssi`, `defer`, or `off`.
	 *
	 * @return string
	 */
	public static function schema_owner() {
		$settings = (array) get_option( 'vakanssi_settings', array() );
		$owner    = isset( $settings['jobposting_schema_owner'] ) ? $settings['jobposting_schema_owner'] : 'vakanssi';

		return in_array( $owner, array( 'vakanssi', 'defer', 'off' ), true ) ? $owner : 'vakanssi';
	}

	/**
	 * Build the JobPosting schema array for a job.
	 *
	 * @param \WP_Post|null $post Job post.
	 * @return array<string, mixed>
	 */
	public function build( $post ) {
		if ( ! $post instanceof \WP_Post ) {
			return array();
		}

		$f      = $this->fields->get( $post->ID );
		$schema = array(
			'@context'           => 'https://schema.org/',
			'@type'              => 'JobPosting',
			// JSON-LD is text, not HTML: get_the_title()'s `&#8217;` would be
			// read literally. JSON_HEX_TAG on output covers a decoded `<`.
			'title'              => PlainText::from_html( wp_strip_all_tags( get_the_title( $post ) ) ),
			// The canonical job URL. Google for Jobs uses it to identify the
			// posting and to send candidates to the right page; without it the
			// listing is eligible but has nothing to point at. It is the same
			// permalink the on-page apply target uses.
			'url'                => get_permalink( $post ),
			'description'        => $this->description( $post ),
			'datePosted'         => get_post_datetime( $post ) ? get_post_datetime( $post )->format( 'c' ) : '',
			'hiringOrganization' => $this->organization(),
			'identifier'         => array(
				'@type' => 'PropertyValue',
				'name'  => $this->org_name(),
				'value' => '' !== $f['identifier'] ? $f['identifier'] : (string) $post->ID,
			),
		);

		// The three optional properties below are gated by the same visibility
		// map as the on-page details block (JobFields::detail_field_visibility()),
		// so hiding a field never leaves it advertised in structured data alone.
		$ts = JobFields::closing_timestamp( $f['valid_through'] );
		if ( null !== $ts && JobFields::detail_field_visible( 'closing' ) ) {
			$schema['validThrough'] = wp_date( 'c', $ts );
		}

		if ( ! empty( $f['employment_types'] ) && JobFields::detail_field_visible( 'employment' ) ) {
			$schema['employmentType'] = array_values( $f['employment_types'] );
		}

		$schema = array_merge( $schema, $this->location( $f ) );

		$salary = $this->base_salary( $f['salary'] );
		if ( ! empty( $salary ) && JobFields::detail_field_visible( 'salary' ) ) {
			$schema['baseSalary'] = $salary;
		}

		/**
		 * Filter the assembled JobPosting schema before output.
		 *
		 * @param array    $schema The schema array.
		 * @param \WP_Post $post   The job post.
		 */
		$schema = apply_filters( 'vakanssi/jobs/schema', $schema, $post );

		return array_filter( $schema );
	}

	/**
	 * Build the hiringOrganization node.
	 *
	 * @return array<string, mixed>
	 */
	private function organization() {
		$org = array(
			'@type'  => 'Organization',
			'name'   => $this->org_name(),
			'sameAs' => home_url( '/' ),
		);

		// Prefer the Settings → Company logo; keep the site icon as fallback.
		$logo_id = absint( vakanssi_setting( 'company_logo_id', 0 ) );
		$logo    = $logo_id ? (string) wp_get_attachment_image_url( $logo_id, 'full' ) : '';
		if ( '' === $logo ) {
			$logo = (string) get_site_icon_url();
		}
		if ( '' !== $logo ) {
			$org['logo'] = $logo;
		}

		return $org;
	}

	/**
	 * Hiring organization display name (filterable), as text.
	 *
	 * WordPress stores the site title through esc_html(), so "AT&T" is
	 * `AT&amp;T` in the option; JSON-LD is read as text, so the name is
	 * decoded once, after the filter.
	 *
	 * @return string
	 */
	private function org_name() {
		$name = (string) vakanssi_setting( 'company_name', '' );
		if ( '' === $name ) {
			$name = get_bloginfo( 'name' );
		}

		/**
		 * Filter the hiring organization name used in schema.
		 *
		 * @param string $name The company-name setting, falling back to the site name.
		 */
		return PlainText::from_html( apply_filters( 'vakanssi/jobs/org_name', $name ) );
	}

	/**
	 * Build jobLocation / jobLocationType / applicantLocationRequirements.
	 *
	 * @param array<string, mixed> $f Job model.
	 * @return array<string, mixed>
	 */
	private function location( array $f ) {
		if ( 'remote' === $f['workplace'] ) {
			$out = array( 'jobLocationType' => 'TELECOMMUTE' );

			$countries = array();
			foreach ( $f['remote_countries'] as $code ) {
				$countries[] = array(
					'@type' => 'Country',
					'name'  => $code,
				);
			}
			if ( $countries ) {
				$out['applicantLocationRequirements'] = 1 === count( $countries ) ? $countries[0] : $countries;
			}

			return $out;
		}

		$address = array_filter(
			array(
				'@type'           => 'PostalAddress',
				'streetAddress'   => $f['address']['street'],
				'addressLocality' => $f['address']['locality'],
				'addressRegion'   => $f['address']['region'],
				'postalCode'      => $f['address']['postal'],
				'addressCountry'  => $f['address']['country'],
			)
		);

		// Only @type present means no real address.
		if ( count( $address ) <= 1 ) {
			return array();
		}

		return array(
			'jobLocation' => array(
				'@type'   => 'Place',
				'address' => $address,
			),
		);
	}

	/**
	 * Build the baseSalary node from the salary sub-model.
	 *
	 * @param array<string, mixed> $salary Salary sub-model.
	 * @return array<string, mixed>
	 */
	private function base_salary( array $salary ) {
		if ( 'hidden' === $salary['mode'] || '' === $salary['currency'] ) {
			return array();
		}

		$value = array(
			'@type'    => 'QuantitativeValue',
			'unitText' => $salary['unit'],
		);

		if ( 'exact' === $salary['mode'] ) {
			if ( '' === $salary['min'] ) {
				return array();
			}
			$value['value'] = 0 + $salary['min'];
		} else {
			if ( '' === $salary['min'] || '' === $salary['max'] ) {
				return array();
			}
			$value['minValue'] = 0 + $salary['min'];
			$value['maxValue'] = 0 + $salary['max'];
		}

		return array(
			'@type'    => 'MonetaryAmount',
			'currency' => $salary['currency'],
			'value'    => $value,
		);
	}

	/**
	 * Resolve a clean description string for schema (no global the_content side effects).
	 *
	 * @param \WP_Post $post Job post.
	 * @return string
	 */
	private function description( $post ) {
		$content = trim( (string) $post->post_content );
		if ( '' === $content ) {
			$content = (string) $post->post_excerpt;
		}

		return wpautop( self::unwrap_shortcodes( $content ) );
	}

	/**
	 * Strip shortcode TAGS out of a job body while keeping whatever they wrap.
	 *
	 * WHY THIS IS NOT do_shortcode()
	 * ------------------------------
	 * This runs on `wp_head`, long before `the_content`. Executing the body's
	 * shortcodes here does not just cost a few queries: it renders them, with
	 * every side effect that implies, into a `<script type="application/ld+json">`.
	 * The documented `[vakanssi_job_apply]` shortcode is the worst case and it
	 * broke both ends at once. `JobDetails::apply_html()` keeps a process-wide
	 * "already rendered this job" latch, so the head render consumed it and the
	 * real page — the one candidates read — came back with **no apply form and no
	 * Apply button at all**; and the form it built instead, nonce, honeypot field
	 * name and signed spam token included, was published inside the JSON-LD for
	 * Google to index.
	 *
	 * WHY NOT strip_shortcodes()
	 * --------------------------
	 * Core's `strip_shortcode_tag()` returns `$m[1] . $m[6]`, dropping the
	 * ENCLOSED content with the tag. A body written in a page builder's layout
	 * shortcodes (`[vc_column_text]We are hiring a…[/vc_column_text]`) would lose
	 * every word of the description, and a JobPosting whose description is empty
	 * is dropped by {@see JobEligibility} — the job would silently leave Google
	 * for Jobs. Google wants the complete job description, so the copy is what we
	 * keep and the markup is what we drop.
	 *
	 * Unregistered tags are left alone, exactly as core leaves them: they are
	 * plain text as far as WordPress is concerned, and this runs late enough
	 * (`wp_head`) that everything real is registered.
	 *
	 * @param string $content Raw job body.
	 * @return string Body with shortcode tags removed and their content kept.
	 */
	public static function unwrap_shortcodes( $content ) {
		$content = (string) $content;
		if ( false === strpos( $content, '[' ) ) {
			return $content;
		}

		$pattern = get_shortcode_regex();

		// Layout shortcodes nest (row > column > text), and one pass only peels
		// the outermost layer, so repeat until it settles. Capped because the
		// body is untrusted: importers fill it from competitor exports and
		// uploaded files.
		for ( $pass = 0; $pass < 6; $pass++ ) {
			$before  = $content;
			$content = preg_replace_callback(
				"/$pattern/",
				static function ( $m ) {
					// [[escaped]] keeps its literal brackets, as in core.
					if ( '[' === $m[1] && ']' === $m[6] ) {
						return substr( $m[0], 1, -1 );
					}

					return $m[1] . ( isset( $m[5] ) ? $m[5] : '' ) . $m[6];
				},
				$content
			);

			// preg_* returns null on a backtrack limit or bad input. Falling
			// back to core's stripper loses enclosed copy but is never a
			// null description and never executes anything.
			if ( null === $content ) {
				return strip_shortcodes( $before );
			}

			if ( $content === $before ) {
				break;
			}
		}

		return $content;
	}
}
