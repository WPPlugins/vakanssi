<?php
/**
 * Google-for-Jobs JobPosting structured data.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Support\PlainText;
use Vakanssi\Support\Svg;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Emits schema.org JobPosting JSON-LD on single job pages — but only when the
 * job is {@see JobEligibility eligible} (published, titled, not password-protected,
 * has a real description, a valid location model, an apply path, valid salary,
 * and is not expired) and when Vakanssi is the configured schema owner.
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
		// Never for sample content. Eligibility already needs a published job,
		// and sample jobs are not published; this also covers one an older
		// version published with only the flag, until the upgrade moves it.
		if ( SampleJobs::is_sample( get_queried_object_id() ) ) {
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
		$schema = array_filter( (array) $schema );

		// `title` and `description` are required JobPosting properties, and
		// array_filter() above drops an empty one silently: an untitled job
		// used to publish a JobPosting with no `title` at all, which Google
		// rejects. Eligibility already withholds such a job; this keeps the
		// builder honest on its own, including after the filter.
		if ( ! self::has_text( $schema, 'title', false ) || ! self::has_text( $schema, 'description', true ) ) {
			return array();
		}

		return $schema;
	}

	/**
	 * Whether a schema property holds visible text.
	 *
	 * The description is HTML, so its tags are not text. The title is
	 * already plain text (decoded in build()), so it is only trimmed of
	 * spaces: stripping tags again would read a title such as "<Senior>",
	 * stored as `&lt;Senior&gt;`, as empty while JobEligibility::has_title()
	 * (which measures the stored value) calls it a title.
	 *
	 * @param array<string, mixed> $schema  Schema.
	 * @param string               $key     Property.
	 * @param bool                 $is_html Whether the value is markup.
	 * @return bool
	 */
	private static function has_text( array $schema, $key, $is_html ) {
		if ( ! isset( $schema[ $key ] ) || ! is_string( $schema[ $key ] ) ) {
			return false;
		}
		if ( $is_html ) {
			return '' !== JobEligibility::visible_text( $schema[ $key ] );
		}

		$squeezed = preg_replace( '/[' . JobEligibility::SPACE_CLASS . ']+/u', '', $schema[ $key ] );

		return '' !== ( null === $squeezed ? trim( $schema[ $key ] ) : $squeezed );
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

		// Prefer the company logo (Settings → General); keep the site icon as fallback.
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
		return PlainText::from_html( \Vakanssi\Support\FilteredString::of( 'vakanssi/jobs/org_name', apply_filters( 'vakanssi/jobs/org_name', $name ), $name ) );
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
		return self::description_for( $post );
	}

	/**
	 * The JobPosting description of a job: its body, or its excerpt when the
	 * body yields no text.
	 *
	 * "No text" is measured on the rendered result, not the raw string, so a
	 * body that is only an image, an empty block or a shortcode tag falls back
	 * to the excerpt exactly as {@see JobEligibility::has_description()} does,
	 * instead of the job reading "Eligible" while no JobPosting is printed.
	 * JobEligibility::evaluate() calls this too, so a job whose description
	 * renders empty is withheld with a reason rather than silently.
	 *
	 * @param \WP_Post $post Job post.
	 * @return string
	 */
	public static function description_for( $post ) {
		$html = self::description_html( (string) $post->post_content );
		if ( '' === JobEligibility::visible_text( $html ) ) {
			$html = self::description_html( (string) $post->post_excerpt );
		}

		return $html;
	}

	/**
	 * Tags kept in the JSON-LD description, with no attributes.
	 *
	 * Google's JobPosting reference says the description must be HTML with at
	 * least paragraph breaks, that the feature recognizes `<p>`, `<ul>` and
	 * `<li>`, and that heading and character-level tags are safe to include
	 * though ignored. Everything else (links, images, embeds, layout wrappers,
	 * classes, inline styles) is dropped and its text kept.
	 *
	 * @return array<string, array<string, bool>>
	 */
	private static function description_tags() {
		$tags = array();
		foreach ( array( 'p', 'br', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'strong', 'b', 'em', 'i' ) as $tag ) {
			$tags[ $tag ] = array();
		}

		return $tags;
	}

	/**
	 * Turn a raw job body into the HTML Google for Jobs expects.
	 *
	 * A job written in the block editor is stored as block markup: every block
	 * is wrapped in `<!-- wp:paragraph -->` comments. Running wpautop() over
	 * that (as this used to) published those comments inside the description
	 * and wrapped them in paragraphs of their own, so Google read
	 * `<p><!-- wp:paragraph --></p>` ahead of every paragraph.
	 *
	 * Block content is assembled the way core renders a static block, from
	 * each block's saved HTML, without running any block's render callback:
	 * like the shortcodes in {@see unwrap_shortcodes()}, a dynamic block run
	 * here would render on `wp_head`, before `the_content`, with every side
	 * effect that implies. Synced patterns (`core/block`) are followed into
	 * their own saved content, because a reused "Benefits" section is part of
	 * the description. Classic content keeps wpautop(), which is what gives it
	 * its paragraphs. Either way shortcode tags are unwrapped, any remaining
	 * comment (`<!--more-->` too) goes, and the markup is reduced to
	 * {@see description_tags()}.
	 *
	 * @param string $content Raw job body (post_content, or the excerpt).
	 * @return string
	 */
	public static function description_html( $content ) {
		$content = (string) $content;
		$blocks  = has_blocks( $content );

		$content = $blocks
			? self::unwrap_shortcodes( self::static_block_html( parse_blocks( $content ) ) )
			: self::unwrap_shortcodes( $content );

		// Script and style bodies are code, not copy: wp_kses() would drop the
		// tags and keep their text. wp_strip_all_tags() uses the same pattern.
		// preg_* returns null on a backtrack limit; keeping the input then is
		// better than publishing an empty description.
		$content = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $content ) ?? $content;
		$content = self::strip_comments( $content );

		if ( ! $blocks ) {
			// After the comments are gone, so a `<!--more-->` or an unclosed
			// comment cannot end up inside (or cut off) a paragraph.
			$content = wpautop( $content );
		}

		// Repaired first: from WordPress 7.2, wp_kses() drops everything after
		// an icon that is not closed properly.
		$content = wp_kses( Svg::repair_markup( $content ), self::description_tags() );
		// wp_kses() keeps comments and normalises a malformed one into a
		// well-formed one, so anything it surfaced goes too.
		$content = force_balance_tags( self::strip_comments( $content ) );

		// An empty block (a paragraph the editor left behind) is an empty pair.
		$content = preg_replace( '#<(p|li|h[1-6])>(?:\s|&nbsp;|<br\s*/?>)*</\1>#i', '', $content ) ?? $content;
		$content = preg_replace( "/\n{3,}/", "\n\n", $content ) ?? $content;

		return trim( $content );
	}

	/**
	 * Remove HTML comments, including an unterminated one at the end.
	 *
	 * @param string $html Markup.
	 * @return string
	 */
	private static function strip_comments( $html ) {
		$html = (string) $html;
		$html = preg_replace( '/<!--.*?-->/s', '', $html ) ?? $html;

		return preg_replace( '/<!--.*$/s', '', $html ) ?? $html;
	}

	/**
	 * The saved HTML of a list of parsed blocks, inner blocks included, with
	 * no render callback run and no block delimiter kept.
	 *
	 * Mirrors how WP_Block::render() stitches `innerContent` (strings, with a
	 * null for each inner block in order), minus the callbacks and filters.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param array<int, bool>                 $seen   Synced-pattern ids already
	 *                                                 being expanded (loop guard).
	 * @param int                              $depth  Nesting depth (bounded,
	 *                                                 as the body is untrusted).
	 * @return string
	 */
	private static function static_block_html( array $blocks, array $seen = array(), $depth = 0 ) {
		if ( $depth > 20 ) {
			return '';
		}

		$out = '';
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			if ( 'core/block' === ( isset( $block['blockName'] ) ? $block['blockName'] : null ) ) {
				$out .= self::synced_pattern_html( $block, $seen, $depth );
				continue;
			}

			$inner  = isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? array_values( $block['innerBlocks'] ) : array();
			$chunks = isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ? $block['innerContent'] : array( isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '' );
			$next   = 0;
			foreach ( $chunks as $chunk ) {
				if ( is_string( $chunk ) ) {
					$out .= $chunk;
				} elseif ( isset( $inner[ $next ] ) ) {
					$out .= self::static_block_html( array( $inner[ $next ] ), $seen, $depth + 1 );
					++$next;
				}
			}
		}

		return $out;
	}

	/**
	 * The saved content of a synced pattern referenced from a job body.
	 *
	 * Only a published `wp_block` is followed, as core's own block does, and
	 * a pattern that (directly or not) contains itself is expanded once.
	 *
	 * @param array<string, mixed> $block Parsed `core/block` block.
	 * @param array<int, bool>     $seen  Ids already being expanded.
	 * @param int                  $depth Nesting depth.
	 * @return string
	 */
	private static function synced_pattern_html( array $block, array $seen, $depth ) {
		$ref = isset( $block['attrs']['ref'] ) ? absint( $block['attrs']['ref'] ) : 0;
		if ( ! $ref || isset( $seen[ $ref ] ) ) {
			return '';
		}

		$pattern = get_post( $ref );
		if ( ! $pattern instanceof \WP_Post || 'wp_block' !== $pattern->post_type || 'publish' !== $pattern->post_status || '' !== (string) $pattern->post_password ) {
			return '';
		}

		$seen[ $ref ] = true;

		return self::static_block_html( parse_blocks( (string) $pattern->post_content ), $seen, $depth + 1 );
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
