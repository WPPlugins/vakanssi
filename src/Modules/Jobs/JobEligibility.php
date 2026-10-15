<?php
/**
 * Google-for-Jobs eligibility validator.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Single source of truth for whether a job may emit JobPosting structured data.
 *
 * Google penalises markup that is incomplete, invisible to users, on a job with
 * no way to apply, or left on an expired listing. This validator runs before any
 * schema is printed and before the apply CTA renders, returning the explicit list
 * of what is missing so the editor sees actionable guidance.
 */
class JobEligibility {

	/**
	 * Minimum meaningful description length (removed characters).
	 */
	const MIN_DESCRIPTION = 30;

	/**
	 * The built-in application form is available on the job page.
	 */
	const APPLY_FORM = 'form';

	/**
	 * The job sends applicants to an external URL.
	 */
	const APPLY_EXTERNAL = 'external';

	/**
	 * No application path exists yet (the intake form is off, or the job is not
	 * published).
	 */
	const APPLY_SOON = 'soon';

	/**
	 * Applications are not being accepted: the job has expired, or it is not a
	 * job at all.
	 */
	const APPLY_CLOSED = 'closed';

	/**
	 * Field reader.
	 *
	 * @var JobFields
	 */
	private $fields;

	/**
	 * Constructor.
	 *
	 * @param JobFields $fields Field reader.
	 */
	public function __construct( JobFields $fields ) {
		$this->fields = $fields;
	}

	/**
	 * Evaluate a job's eligibility.
	 *
	 * @param int $post_id Job id.
	 * @return array{eligible: bool, missing: array<int, string>}
	 */
	public function evaluate( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || JobPostType::POST_TYPE !== $post->post_type ) {
			return array(
				'eligible' => false,
				'missing'  => array( __( 'Not a job.', 'vakanssi' ) ),
			);
		}

		$f       = $this->fields->get( $post_id );
		$missing = array();

		if ( 'publish' !== $post->post_status ) {
			$missing[] = __( 'Publish the job.', 'vakanssi' );
		}
		if ( '' !== (string) $post->post_password ) {
			// Names the consequence, because it is no longer only a schema
			// matter: a protected job is now withheld from the careers listing
			// and its own page too, and an editor who sets a password should
			// not have to discover that by looking at the careers page.
			$missing[] = __( 'Remove password protection; it also keeps the job off your careers page.', 'vakanssi' );
		}
		if ( ! $this->has_description( $post ) ) {
			$missing[] = __( 'Add a real job description (more than a title).', 'vakanssi' );
		}

		if ( 'remote' === $f['workplace'] ) {
			if ( empty( $f['remote_countries'] ) ) {
				$missing[] = __( 'Add at least one eligible country for this remote job.', 'vakanssi' );
			}
		} else {
			if ( '' === $f['address']['country'] ) {
				$missing[] = __( 'Add the job location country code.', 'vakanssi' );
			}
			if ( '' === $f['address']['locality'] ) {
				$missing[] = __( 'Add the job city / locality.', 'vakanssi' );
			}
		}

		if ( ! $this->has_apply_path( $post_id, $f ) ) {
			$missing[] = __( 'Add a way to apply (an external apply URL, or the built-in form once enabled).', 'vakanssi' );
		}

		if ( self::is_expired( $f['valid_through'] ) ) {
			$missing[] = __( 'Update the closing date; this job has expired.', 'vakanssi' );
		}

		if ( $this->salary_invalid( $f['salary'] ) ) {
			$missing[] = __( 'Fix the salary: set a currency and a valid amount (minimum not above maximum).', 'vakanssi' );
		}

		return array(
			'eligible' => empty( $missing ),
			'missing'  => $missing,
		);
	}

	/**
	 * Convenience boolean check.
	 *
	 * @param int $post_id Job id.
	 * @return bool
	 */
	public function is_eligible( $post_id ) {
		$result = $this->evaluate( $post_id );

		return $result['eligible'];
	}

	/**
	 * The single answer to "can a candidate apply to this job, and how?"
	 *
	 * Two surfaces ask that question: the apply CTA on the job page
	 * ({@see JobDetails::apply_html()}) and the optional Apply control on the
	 * careers listing row. They must never disagree, because a listing that
	 * offers Apply on a job whose page says applications are closed costs the
	 * employer their credibility in front of the candidate. So neither surface
	 * derives the answer itself: both switch on this method, and adding a state
	 * here reaches both at once.
	 *
	 * The branch order mirrors `apply_html()` exactly, including the draft case
	 * (the intake form declines to render on an unpublished job, which reads to
	 * the visitor as "not open yet", not "closed").
	 *
	 * @param int $post_id Job id.
	 * @return string One of the APPLY_* constants.
	 */
	public function apply_state( $post_id ) {
		$post_id = (int) $post_id;
		$post    = get_post( $post_id );

		if ( ! $post instanceof \WP_Post || JobPostType::POST_TYPE !== $post->post_type ) {
			return self::APPLY_CLOSED;
		}

		$f = $this->fields->get( $post_id );

		if ( self::is_expired( $f['valid_through'] ) ) {
			return self::APPLY_CLOSED;
		}

		if ( '' !== $f['apply_url'] ) {
			return self::APPLY_EXTERNAL;
		}

		if ( 'publish' !== $post->post_status ) {
			return self::APPLY_SOON;
		}

		return $this->has_apply_path( $post_id, $f ) ? self::APPLY_FORM : self::APPLY_SOON;
	}

	/**
	 * Whether a job has a usable application path.
	 *
	 * @param int                  $post_id Job id.
	 * @param array<string, mixed> $f       Job model.
	 * @return bool
	 */
	public function has_apply_path( $post_id, array $f ) {
		if ( '' !== $f['apply_url'] ) {
			return true;
		}

		/**
		 * Filter whether an internal application path exists for a job.
		 *
		 * The intake module returns true once its native form is available.
		 *
		 * @param bool $has     Whether an apply path exists.
		 * @param int  $post_id The job id.
		 */
		return (bool) apply_filters( 'vakanssi/jobs/has_apply_path', false, $post_id );
	}

	/**
	 * Whether a closing date has passed (site timezone, end-of-day).
	 *
	 * @param string $valid_through Y-m-d date, or ''.
	 * @return bool
	 */
	public static function is_expired( $valid_through ) {
		$ts = JobFields::closing_timestamp( $valid_through );

		return null !== $ts && $ts < time();
	}

	/**
	 * Whether the post has a meaningful description.
	 *
	 * @param \WP_Post $post Job post.
	 * @return bool
	 */
	private function has_description( $post ) {
		$text = trim( wp_strip_all_tags( (string) $post->post_content ) );
		if ( '' === $text ) {
			$text = trim( wp_strip_all_tags( (string) $post->post_excerpt ) );
		}

		return mb_strlen( $text ) >= self::MIN_DESCRIPTION;
	}

	/**
	 * Whether the salary, when shown, is internally inconsistent.
	 *
	 * @param array<string, mixed> $salary Salary sub-model.
	 * @return bool
	 */
	private function salary_invalid( array $salary ) {
		if ( 'hidden' === $salary['mode'] ) {
			return false;
		}

		if ( '' === $salary['currency'] ) {
			return true;
		}

		if ( 'exact' === $salary['mode'] ) {
			return '' === $salary['min'];
		}

		// Range mode: need both, and min must not exceed max.
		if ( '' === $salary['min'] || '' === $salary['max'] ) {
			return true;
		}

		return (float) $salary['min'] > (float) $salary['max'];
	}
}
