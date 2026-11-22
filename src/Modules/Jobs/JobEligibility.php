<?php
/**
 * Google-for-Jobs eligibility validator.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Support\VisibleText;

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
	 * Applications are not being accepted: the job has expired (and
	 * `vakanssi/intake/block_expired_jobs` has not kept it open), or it is not
	 * a job at all.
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
		if ( ! self::has_title( $post ) ) {
			// Google rejects a JobPosting without a title, and the schema
			// builder used to drop the empty key and publish the rest.
			$missing[] = __( 'Add a job title.', 'vakanssi' );
		}
		if ( '' !== (string) $post->post_password ) {
			// Names the consequence, because it is no longer only a schema
			// matter: a protected job is now withheld from the careers listing
			// and its own page too, and an editor who sets a password should
			// not have to discover that by looking at the careers page.
			$missing[] = __( 'Remove password protection; it also keeps the job off your careers page.', 'vakanssi' );
		}
		if ( ! self::description_publishes( $post ) ) {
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
			// A city of only invisible characters (zero-width or no-break
			// spaces) is no city.
			if ( ! VisibleText::has_visible( $f['address']['locality'] ) ) {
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

		if ( self::closed_by_expiry( $post_id, $f['valid_through'] ) ) {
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
	 * Whether a job has stopped taking applications because its closing date
	 * has passed: it has expired AND `vakanssi/intake/block_expired_jobs`
	 * (docs/HOOKS.md) still says to refuse them.
	 *
	 * The one place that filter is asked. The apply endpoint
	 * ({@see \Vakanssi\Modules\Intake\CaptureService::job_closed()}) and the
	 * job page ({@see apply_state()}) both call this, so a site that keeps an
	 * expired job open gets the form on the page as well as at the endpoint,
	 * and the two cannot disagree. Search visibility is not decided here: an
	 * expired job leaves Google either way ({@see is_expired()}).
	 *
	 * @param int    $job_id        Job id.
	 * @param string $valid_through Y-m-d closing date, or ''.
	 * @return bool
	 */
	public static function closed_by_expiry( $job_id, $valid_through ) {
		if ( ! self::is_expired( $valid_through ) ) {
			return false;
		}

		return (bool) apply_filters( 'vakanssi/intake/block_expired_jobs', true, (int) $job_id );
	}

	/**
	 * Whether a closed job's description is hidden from visitors: the owner
	 * chose "Hide the job description once the position has closed" and the
	 * job is closed by its date. The job page then shows only the closed
	 * notice ({@see JobDetails}), and the link preview prints no description
	 * ({@see SocialPreview}); one check, so the two cannot drift.
	 *
	 * @param int    $job_id        Job post id.
	 * @param string $valid_through Y-m-d closing date, or ''.
	 * @return bool
	 */
	public static function hides_description( $job_id, $valid_through ) {
		return self::closed_by_expiry( $job_id, $valid_through ) && ! empty( vakanssi_setting( 'expired_hide_description', false ) );
	}

	/**
	 * The markup with tags, comments (block delimiters included) and
	 * script/style bodies removed, then trimmed; entities are not decoded
	 * here. The first step of {@see visible_text()}, which the rules count.
	 *
	 * The job editor's live readiness checklist re-implements both in
	 * assets/js/job-editor.js (`ruleText()`, `visibleText()`), so the two
	 * cannot disagree about a job being typed. tests/fixtures/job-readiness-rules.json
	 * holds the cases both sides are tested against (JobReadinessRulesParityTest
	 * and tests/js/job-editor-readiness-live.test.js); change one side and the
	 * other fails.
	 *
	 * @param string $html Title or body markup.
	 * @return string
	 */
	public static function rule_text( $html ) {
		return trim( wp_strip_all_tags( (string) $html ) );
	}

	/**
	 * Characters the rules treat as space: ASCII whitespace plus the Unicode
	 * spaces an entity can decode to. An explicit list (not \s), so the PCRE
	 * pattern here and the JavaScript one in job-editor.js match the same
	 * characters.
	 */
	const SPACE_CLASS = ' \t\n\x0B\f\r\x{00A0}\x{1680}\x{2000}-\x{200B}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

	/**
	 * The text a reader sees: {@see rule_text()}, with entities decoded
	 * (`&nbsp;` is a space, `&amp;` one character) and every run of space
	 * squeezed to one, then trimmed. This is what the title and description
	 * rules count, so a body of `&nbsp;` or `&#160;` is not a description.
	 * Mirrored by `visibleText()` in assets/js/job-editor.js.
	 *
	 * @param string $html Title or body markup.
	 * @return string
	 */
	public static function visible_text( $html ) {
		$text     = html_entity_decode( self::rule_text( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$squeezed = preg_replace( '/[' . self::SPACE_CLASS . ']+/u', ' ', $text );
		// preg_* returns null on invalid UTF-8; the undecorated text is then
		// the better answer than none.
		$text = null === $squeezed ? $text : $squeezed;

		return trim( $text, ' ' );
	}

	/**
	 * The visible text with every space removed: what "the body has not been
	 * edited" is compared on.
	 *
	 * Not a measure of anything, only an identity. The same stored body
	 * reaches the browser with different separators: the classic editor's
	 * Visual tab returns `<p>A</p><p>B</p>` (through removep(), "A\n\nB")
	 * for a body stored compactly as `<p>A</p><p>B</p>`, whose visible text
	 * here is "AB"; `A<br>B` and `<ul><li>A</li><li>B</li></ul>` likewise.
	 * Comparing with the separators removed on both sides makes that the
	 * same body. Mirrored by `textKey()` in assets/js/job-editor.js.
	 *
	 * @param string $html Body or excerpt markup.
	 * @return string
	 */
	public static function text_key( $html ) {
		$text = self::visible_text( $html );
		$key  = preg_replace( '/[' . self::SPACE_CLASS . ']+/u', '', $text );

		return null === $key ? $text : $key;
	}

	/**
	 * Whether the job has a title.
	 *
	 * @param \WP_Post $post Job post.
	 * @return bool
	 */
	public static function has_title( $post ) {
		return '' !== self::visible_text( $post->post_title );
	}

	/**
	 * Whether the job's description will actually be published: it passes
	 * {@see has_description()} AND the JobPosting description built from it
	 * has text.
	 *
	 * The second half is the one server-side refinement of the shared rule:
	 * the length rule applied to what is actually published. They differ
	 * only where the browser cannot follow: shortcode tags (unwrapped, so a
	 * body of only tags publishes nothing), a synced pattern (expanded), and
	 * the excerpt fallback when the body renders no text. Google rejects a
	 * JobPosting without a description, so the builder withholds it; this
	 * keeps "Eligible" from claiming otherwise. The editor checklist cannot render
	 * the body in the browser: it uses this verdict (the page-load snapshot)
	 * while the body is unchanged since load, and the shared rule once it is
	 * edited.
	 *
	 * @param \WP_Post $post Job post.
	 * @return bool
	 */
	public static function description_publishes( $post ) {
		return self::has_description( $post )
			&& mb_strlen( self::visible_text( JobPostingSchema::description_for( $post ) ) ) >= self::MIN_DESCRIPTION;
	}

	/**
	 * Whether the post has a meaningful description: at least
	 * {@see MIN_DESCRIPTION} characters of body text, or of excerpt text when
	 * the body has none.
	 *
	 * @param \WP_Post $post Job post.
	 * @return bool
	 */
	public static function has_description( $post ) {
		$text = self::visible_text( $post->post_content );
		if ( '' === $text ) {
			$text = self::visible_text( $post->post_excerpt );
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
