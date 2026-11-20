<?php
/**
 * Visible single-job details and application call-to-action.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Support\FilteredString;
use Vakanssi\Support\Iso;
use Vakanssi\Support\Svg;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the on-page job facts (location, workplace, employment, salary, closing
 * date) and the apply CTA, auto-appended to single job content.
 *
 * This satisfies two Google policies the schema alone cannot: every value present
 * in the JobPosting markup is also visible to users (built from the same
 * {@see JobFields} model), and every eligible job exposes a way to apply.
 */
class JobDetails {

	/**
	 * Field reader.
	 *
	 * @var JobFields
	 */
	private $fields;

	/**
	 * Guards against double-appending within one render.
	 *
	 * @var bool
	 */
	private $rendered = false;

	/**
	 * True while this instance builds an append. Building one can run
	 * the_content again (related_html()'s wp_reset_postdata() fires
	 * `the_post`, where some plugins run the_content); the nested pass gets
	 * its content back as it came instead of appending inside the append.
	 *
	 * @var bool
	 */
	private $appending = false;

	/**
	 * Jobs whose apply markup has already been emitted this request, keyed by
	 * {@see slot()} (site and job id). Static because each producer (content
	 * append, shortcode, Elementor widget) builds its own JobDetails, so an
	 * instance flag would not see them.
	 *
	 * @var array<string, bool>
	 */
	private static $apply_rendered = array();

	/**
	 * Jobs whose details block the page has already placed itself this request
	 * ([vakanssi_job_details], or the Elementor Job Details widget, which renders
	 * through that shortcode), keyed by {@see slot()}. The content append then
	 * leaves its own copy out, so the page shows the block once. Static for the
	 * same reason as {@see $apply_rendered}.
	 *
	 * @var array<string, bool>
	 */
	private static $details_placed = array();

	/**
	 * Jobs whose apply FORM (an element with id="vakanssi-apply", not the
	 * post-submission panel) a visible render has already put on the page this
	 * request, keyed by {@see slot()} IN RENDER ORDER: the first key is the
	 * form a `#vakanssi-apply` link lands on, because the browser jumps to the
	 * first element with that id. The jump link under a job's title prints only
	 * when that first form is the job's own. Static for the same reason as
	 * {@see $apply_rendered}.
	 *
	 * @var array<string, bool>
	 */
	private static $apply_anchor = array();

	/**
	 * The application form (or its "Application received" panel) the Intake
	 * module put on `vakanssi/jobs/apply_markup` in the filter pass now
	 * running, keyed by {@see slot()}. apply_html() prints it when a later
	 * callback returns a value that cannot be printed, instead of the
	 * "open soon" line the filter was given. See {@see offer_apply_form()}.
	 *
	 * @var array<string, string>
	 */
	private static $offered_form = array();

	/**
	 * Record the form markup the plugin's own `vakanssi/jobs/apply_markup`
	 * callback returned for a job, so a later callback that returns an array
	 * or an object without __toString() leaves the page with that form rather
	 * than the filter's starting value. Called by ApplicationForm::render().
	 * What each callback receives does not change.
	 *
	 * @param int    $post_id Job id.
	 * @param string $html    The markup it returned.
	 * @return void
	 */
	public static function offer_apply_form( $post_id, $html ) {
		self::$offered_form[ self::slot( $post_id ) ] = (string) $html;
	}

	/**
	 * The form offered in the pass that just ran for a slot, or `$default`
	 * when none was; then the record the pass found is put back.
	 *
	 * @param string      $slot    {@see slot()}.
	 * @param string      $default The value the filter was given.
	 * @param string|null $outer   The record before the pass, if any.
	 * @return string
	 */
	private static function take_offered_form( $slot, $default, $outer ) {
		$form = isset( self::$offered_form[ $slot ] ) ? self::$offered_form[ $slot ] : $default;
		unset( self::$offered_form[ $slot ] );
		if ( null !== $outer ) {
			self::$offered_form[ $slot ] = $outer;
		}
		return $form;
	}

	/**
	 * The key the once-per-request records above use: the site AND the job.
	 *
	 * Job ids are per site on a network, so a page that renders another site's
	 * job through switch_to_blog() (a network careers widget, say) used to take
	 * the slot of this site's job with the same number: that job's form came
	 * back empty, or its jump link pointed at the other site's form.
	 *
	 * @param int $post_id Job id on the current site.
	 * @return string
	 */
	private static function slot( $post_id ) {
		return get_current_blog_id() . ':' . (int) $post_id;
	}

	/**
	 * Constructor.
	 *
	 * @param JobFields $fields Field reader.
	 */
	public function __construct( JobFields $fields ) {
		$this->fields = $fields;
	}

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		// The content filter is added only once the request is known to be a
		// single job page (see register_content_filter()), so it never runs on
		// any other post's content.
		add_action( 'wp', array( $this, 'register_content_filter' ) );
		add_shortcode( 'vakanssi_job_details', array( $this, 'details_shortcode' ) );

		// Optionally strip the theme's published-date / author blocks from single
		// job pages. Only hook when a toggle is on, so unaffected sites pay
		// nothing, and only once the request is known to be a single job page.
		if ( $this->setting_on( 'single_hide_date' ) || $this->setting_on( 'single_hide_author' ) ) {
			add_action( 'wp', array( $this, 'hide_post_meta_on_job_pages' ) );
		}
	}

	/**
	 * Append the job details to `the_content`, on single job pages only.
	 *
	 * Hooked on `wp`, when the main query is known, the same way
	 * {@see hide_post_meta_on_job_pages()} adds its block filters. On every
	 * other request the filter is never added, so other posts' content never
	 * passes through this plugin. Removed again when `wp` runs for a request
	 * that is not a job page (a second main query in one process, as the test
	 * suite does).
	 *
	 * @return void
	 */
	public function register_content_filter() {
		if ( ! is_singular( JobPostType::POST_TYPE ) ) {
			remove_filter( 'the_content', array( $this, 'append_to_content' ), 20 );
			return;
		}

		add_filter( 'the_content', array( $this, 'append_to_content' ), 20 );
	}

	/**
	 * On a single job page, blank the theme's core Post Date / Post Author
	 * blocks when the matching "hide" setting is on. Hooked on `wp`, when the
	 * main query is known. Block themes render their whole template through
	 * core's block renderer; classic themes print bylines in PHP and are
	 * unaffected.
	 *
	 * Uses core's own `__return_empty_string` on the block-specific
	 * `render_block_{$name}` filter, so no plugin callback ever hands a block's
	 * markup back to WordPress: the filter only ever answers ''. That filter
	 * runs inside WP_Block::render(), so inner blocks (a date inside a Group or
	 * a query loop) are covered too.
	 *
	 * @return void
	 */
	public function hide_post_meta_on_job_pages() {
		if ( ! is_singular( JobPostType::POST_TYPE ) ) {
			return;
		}

		if ( $this->setting_on( 'single_hide_date' ) ) {
			add_filter( 'render_block_core/post-date', '__return_empty_string' );
		}
		if ( $this->setting_on( 'single_hide_author' ) ) {
			add_filter( 'render_block_core/post-author', '__return_empty_string' );
			add_filter( 'render_block_core/post-author-name', '__return_empty_string' );
		}
	}

	/**
	 * Append details + apply CTA to the single job's content.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function append_to_content( $content ) {
		// get_the_excerpt() on a job with no hand-written excerpt builds one by
		// running the_content (wp_trim_excerpt()), inside the main loop when a
		// theme prints a summary above the body. Appending there leaked the facts
		// into the excerpt text and took $this->rendered, so the real body pass
		// came back with no details and no apply form.
		if ( doing_filter( 'get_the_excerpt' ) ) {
			return $content;
		}

		// A theme or plugin may print the whole page during template_redirect
		// and exit, or render the content there and throw it away before the
		// normal page; nothing tells the two apart while they run. So a pass
		// during template_redirect neither reads nor sets the once-per-page
		// flags ($this->rendered, and the details block placed by the page):
		// no earlier pass can stop it appending, and it cannot stop a later
		// one. A template_redirect render can repeat a part, never remove one.
		// The shortcodes treat it the same way (render_is_visible()).
		$template_redirect = doing_action( 'template_redirect' );

		// Registered only on a single job page (register_content_filter()).
		// These guards keep the append to the main loop: a widget or a
		// related-posts block that runs the_content outside it gets its content
		// back as it came. Outside template_redirect the once-per-page flag
		// stops any pass after the first (a nested loop that runs before the
		// job's own content can still take that first pass, as in 1.3.0);
		// during template_redirect, where that flag is not used, a secondary
		// loop nested in the main one still passes in_the_loop() and
		// is_main_query(), so the post must be the queried job itself.
		if ( $this->appending
			|| ( $this->rendered && ! $template_redirect )
			|| ( $template_redirect && (int) get_the_ID() !== (int) get_queried_object_id() )
			|| ! in_the_loop()
			|| ! is_main_query() ) {
			return $content;
		}

		// A password is the site owner saying "this role is not for the public",
		// and `$content` here is already core's password FORM, not the job. So
		// everything below would be published UNDER that form: the facts block
		// (location, salary, closing date), the cross-links, and a submittable
		// application form with a live nonce, letting a visitor apply to a role
		// they were not allowed to read. Only the JobPosting markup honoured the
		// password, because JobEligibility happens to check post_password; every
		// other producer had never been told. Left as `$content` so the reader
		// who HAS entered the password still gets the whole page: this predicate
		// is per visitor, not per post.
		if ( post_password_required( get_post() ) ) {
			return $content;
		}

		if ( ! $template_redirect ) {
			$this->rendered = true;
		}

		$this->appending = true;
		try {
			$post_id = get_the_ID();

			// A sample job's page opens only for staff (its status is not public;
			// see SampleJobs), as a preview. Say so first, so nobody mistakes it
			// for a live role.
			$sample = SampleJobs::is_sample( $post_id ) && SampleJobs::viewer_is_staff() ? wp_kses_post( SampleJobs::staff_notice( 'job' ) ) : '';

			// On an expired job, the admin can opt to replace the whole listing with
			// just the closed notice; the noindex + dropped schema already keep it
			// out of search either way. Not on one that
			// `vakanssi/intake/block_expired_jobs` keeps open: that page still
			// takes applications, so it keeps its description and form.
			$f = $this->fields->get( $post_id );
			if ( JobEligibility::closed_by_expiry( $post_id, $f['valid_through'] ) && $this->setting_on( 'expired_hide_description' ) ) {
				return $sample . wp_kses( Svg::strip_unsafe_elements( $this->closed_notice() ), Svg::apply_form() );
			}

			// The details block can be dropped from the auto-append — the owner may
			// place it themselves with [vakanssi_job_details], or leave it off. The
			// schema and the rest of the appended block are unaffected. It is also
			// left out when the page already showed it: a [vakanssi_job_details] in
			// the body renders at the_content priority 11, before this append at 20,
			// and a widget above the content renders earlier still. Not during
			// template_redirect (see above).
			$details = ( $this->setting_on( 'hide_job_details' ) || ( isset( self::$details_placed[ self::slot( $post_id ) ] ) && ! $template_redirect ) ) ? '' : $this->details_html( $post_id );

			// The "Other open roles" cross-links can be turned off too (a pure UX
			// choice — no structured-data implications).
			$related = $this->setting_on( 'hide_related' ) ? '' : $this->related_html( $post_id );

			// WordPress prints what the_content returns, so what the plugin appends
			// is escaped here, where it leaves the plugin: the details, apply and
			// related blocks each end in a public filter. Only the appended part,
			// never $content: that is the post body, already filtered when it was
			// saved, and running it through this allowlist would strip the embeds
			// and iframes an author with unfiltered_html put there.
			// tests/Integration/JobPageKsesTest.php proves the allowlist lossless
			// on the fullest appended block.
			// The jump to the form goes BEFORE the description: on a phone the
			// form starts below the whole description and the details box, and
			// this is the one way to reach it without scrolling past both.
			// Built from the same apply_state() as the form itself, so it shows
			// only when the page really takes applications.
			// The apply block is built first, so the jump can tell whether a
			// form target exists on this page (in this block, or rendered
			// earlier by the body or a widget).
			// The jump can be turned off in Settings, which skips it before its
			// `vakanssi/jobs/apply_jump_markup` filter, as `hide_related` does
			// for "Other open roles". The form it points at is unaffected.
			// Off unless asked for (owner, 2026-11-20): a site that never saved
			// `hide_apply_jump` gets no button; only a stored `false` (the box
			// unticked on the Jobs & Careers tab) shows it. Admin's
			// render_hide_apply_jump_field() reads the same default.
			$apply = $this->apply_html( $post_id );
			$jump  = $this->setting_on( 'hide_apply_jump', true ) ? '' : wp_kses( Svg::strip_unsafe_elements( $this->apply_jump_html( $post_id, $apply ) ), Svg::apply_form() );

			return $sample . $jump . $content . wp_kses(
				Svg::strip_unsafe_elements( $details . $apply . $related . $this->back_link_html() ),
				Svg::apply_form()
			);
		} finally {
			$this->appending = false;
		}
	}

	/**
	 * "Other open roles" — up to three more open jobs, preferring the same
	 * department, shown after the apply block. Empty string when there are none.
	 *
	 * @param int $post_id Current job id.
	 * @return string
	 */
	private function related_html( $post_id ) {
		$args = array(
			'post_type'           => JobPostType::POST_TYPE,
			'post_status'         => 'publish',
			'posts_per_page'      => 3,
			'post__not_in'        => array( $post_id ),
			'no_found_rows'       => true,
			'ignore_sticky_posts' => true,
			'orderby'             => 'date',
			'order'               => 'DESC',
			// A protected role is not an "other open role" a stranger may be
			// pointed at: the link would carry its title, its team and its
			// location out of the page that was meant to withhold them. One of
			// the three listing queries that has to agree; the others are
			// Shortcodes::query_jobs() and CareersArchive::archive_query().
			'has_password'        => false,
			'meta_query'          => $this->open_meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- at most 3 related jobs (posts_per_page 3, no_found_rows); open_meta_query() keeps jobs past their closing date out.
		);

		// Prefer roles on the same team, but fall back to any recent open roles
		// so the section still helps candidates when a team has only one opening.
		$terms = get_the_terms( $post_id, JobTaxonomies::DEPARTMENT );
		if ( is_array( $terms ) && ! empty( $terms ) ) {
			$same_team              = $args;
			$same_team['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- the same 3-job related query, narrowed to the current job's departments by term id.
				array(
					'taxonomy' => JobTaxonomies::DEPARTMENT,
					'field'    => 'term_id',
					'terms'    => wp_list_pluck( $terms, 'term_id' ),
				),
			);
			$query                  = new \WP_Query( $same_team );
			if ( ! $query->have_posts() ) {
				$query = new \WP_Query( $args );
			}
		} else {
			$query = new \WP_Query( $args );
		}

		if ( ! $query->have_posts() ) {
			return '';
		}

		// Each role is drawn in the careers list's own row language: the
		// row link, title, facts and chevron classes of a listing row
		// (Shortcodes::render_job_row()), so the two read as one list and
		// share one set of type, rule, hover and focus styles. The
		// vakanssi-related-* classes stay alongside for Custom CSS written
		// against them. Each fact is its own span, so the list's separator
		// dots go between them, as in a careers row.
		$chevron = '<span class="vakanssi-job-go" aria-hidden="true"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M9 6l6 6-6 6"></path></svg></span>';
		$items   = '';
		foreach ( $query->posts as $related ) {
			$rf    = $this->fields->get( $related->ID );
			$facts = '';
			foreach ( array_filter( array( $this->location_text( $rf ), $this->employment_text( $rf ) ) ) as $fact ) {
				$facts .= '<span class="vakanssi-job-fact">' . esc_html( $fact ) . '</span>';
			}
			$items .= sprintf(
				'<li class="vakanssi-related-item"><a class="vakanssi-job-link" href="%1$s"><span class="vakanssi-job-main"><span class="vakanssi-related-role vakanssi-job-title">%2$s</span>%3$s</span>%4$s</a></li>',
				esc_url( (string) get_permalink( $related ) ),
				esc_html( get_the_title( $related ) ),
				'' !== $facts ? '<span class="vakanssi-related-meta vakanssi-job-meta">' . $facts . '</span>' : '',
				$chevron
			);
		}
		wp_reset_postdata();

		$html = '<nav class="vakanssi-related" aria-label="' . esc_attr__( 'Other open roles', 'vakanssi' ) . '">'
			. '<h2 class="vakanssi-related-heading">' . esc_html__( 'Other open roles', 'vakanssi' ) . '</h2>'
			. '<ul class="vakanssi-related-list">' . $items . '</ul></nav>';

		/**
		 * Filter the "Other open roles" markup on single job pages. Return your
		 * own HTML to replace it; an empty string removes the section. It is
		 * printed through wp_kses( ..., Svg::apply_form() ), so scripts, iframes
		 * and event handlers do not survive. Pairs with the `hide_related`
		 * setting (which drops it from the auto-append entirely).
		 *
		 * @param string $html    Default markup (values escaped).
		 * @param int    $post_id Current job id.
		 */
		return FilteredString::of( 'vakanssi/jobs/related_markup', apply_filters( 'vakanssi/jobs/related_markup', $html, $post_id ), $html );
	}

	/**
	 * A "back to all positions" link to the canonical careers listing.
	 *
	 * @return string
	 */
	private function back_link_html() {
		// Prefer the site's configured careers page; fall back to the post-type
		// archive so the link still resolves (and doesn't silently vanish) when
		// no page is set. Both empty — no careers page and the archive disabled —
		// is a genuine dead end, so we omit the link.
		$url = $this->careers_url();
		if ( '' === $url ) {
			$url = (string) get_post_type_archive_link( JobPostType::POST_TYPE );
		}
		if ( '' === $url ) {
			return '';
		}

		return '<p class="vakanssi-single-back"><a href="' . esc_url( $url ) . '">'
			. esc_html__( 'View all open positions', 'vakanssi' ) . '</a></p>';
	}

	/**
	 * meta_query fragment that keeps only open (non-expired) jobs — no closing
	 * date, an empty one, or one today-or-later. Mirrors the listing query.
	 *
	 * @return array<int|string, mixed>
	 */
	private function open_meta_query() {
		return array(
			'relation' => 'OR',
			array(
				'key'     => JobFields::META_VALID_THROUGH,
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => JobFields::META_VALID_THROUGH,
				'value'   => '',
				'compare' => '=',
			),
			array(
				'key'     => JobFields::META_VALID_THROUGH,
				'value'   => current_time( 'Y-m-d' ),
				'compare' => '>=',
				'type'    => 'DATE',
			),
		);
	}

	/**
	 * `[vakanssi_job_details]` shortcode.
	 *
	 * @param array<string, string>|string $atts Attributes.
	 * @return string
	 */
	public function details_shortcode( $atts ) {
		// details_html() ends in the public vakanssi/jobs/details_markup
		// filter, and WordPress prints what a shortcode returns as is.
		// tests/Integration/JobDetailsKsesTest.php proves Svg::rich() keeps
		// every part of the fullest details block.
		$atts    = shortcode_atts( array( 'id' => 0 ), $atts, 'vakanssi_job_details' );
		$post_id = absint( $atts['id'] );
		if ( ! $post_id && is_singular( JobPostType::POST_TYPE ) ) {
			$post_id = (int) get_queried_object_id();
		}

		$html = $post_id ? wp_kses( Svg::strip_unsafe_elements( $this->details_html( $post_id ) ), Svg::rich() ) : '';

		// Tell the content append the page has placed this job's block, so it
		// does not print a second one. Only a render the visitor can see counts:
		// a hidden pass (an SEO plugin reading the content in the head, an
		// excerpt) that claimed the slot would leave the page with no block.
		if ( '' !== $html && self::render_is_visible() ) {
			self::$details_placed[ self::slot( $post_id ) ] = true;
		}

		return $html;
	}

	/**
	 * Whether what is being rendered right now can reach the visitor.
	 *
	 * Hidden passes are the ones whose output may never reach the page body:
	 * anything during `wp`, `template_redirect` or `wp_head`; the `get_header`
	 * action (Elementor Pro's theme support renders the theme's header.php there
	 * into a buffer it throws away); excerpt building; and a the_content run
	 * outside the main loop (SEO plugins and related-posts widgets read a post's
	 * content that way). Everything else counts as visible, including the
	 * theme's own header.php, which runs after the get_header action has
	 * finished. The `get_footer` action is NOT hidden: Elementor Pro's theme
	 * support prints its visible footer, and wp_footer with any popups, inside
	 * it, and the footer comes after the content anyway.
	 *
	 * Known cost: Elementor Pro's theme support also prints its own (visible)
	 * header template inside get_header, so a Job Details or Apply widget in
	 * that header, on a theme without Elementor locations, shows a second copy.
	 *
	 * The once-per-page latches only listen to visible renders: a hidden pass
	 * that took a slot made the details block or the apply form vanish, and a
	 * missing block is worse than a repeated one (Google wants every JobPosting
	 * value visible, and a candidate needs the form).
	 *
	 * `template_redirect` is on the list although a theme or plugin may print
	 * the whole page there and exit: no render can tell whether its output
	 * will be printed or thrown away, so a render there never takes a slot and
	 * is never refused one. Such a page shows a part twice when the body or a
	 * widget also places it, which is the cheaper failure.
	 *
	 * @return bool
	 */
	private static function render_is_visible() {
		foreach ( array( 'wp', 'template_redirect', 'wp_head', 'get_header' ) as $hidden ) {
			if ( doing_action( $hidden ) ) {
				return false;
			}
		}
		if ( doing_filter( 'get_the_excerpt' ) ) {
			return false;
		}

		return ! ( doing_filter( 'the_content' ) && ! ( in_the_loop() && is_main_query() ) );
	}

	/**
	 * Build the visible details block. Mirrors exactly what the schema emits.
	 *
	 * @param int $post_id Job id.
	 * @return string
	 */
	public function details_html( $post_id ) {
		// [vakanssi_job_details id="..."] and the Elementor Job Details widget
		// take ANY post id, so this is where "may this visitor see this job"
		// has to be answered. Without it a draft, pending, scheduled, private or
		// trashed job, or a post of another type, printed its location and salary
		// to a logged-out visitor on any page an Author could edit. A job shows
		// when it is published, or when core says the current user may read it
		// (`read_post`: for an unpublished job that is the right to edit it, which
		// includes its own author, or to read private posts), so an editor or the
		// author can still preview a draft on a page.
		$job = get_post( (int) $post_id );
		if ( ! $job instanceof \WP_Post || JobPostType::POST_TYPE !== $job->post_type ) {
			return '';
		}
		if ( 'publish' !== $job->post_status && ! current_user_can( 'read_post', $job->ID ) ) {
			return '';
		}

		// Same reason as apply_html(): [vakanssi_job_details id="..."] and the
		// Elementor Job Details widget reach this method without going through
		// the content append, and these rows are precisely the facts a password
		// was set to withhold.
		if ( post_password_required( (int) $post_id ) ) {
			return '';
		}

		wp_enqueue_style( 'vakanssi-careers' );

		$f    = $this->fields->get( $post_id );
		$rows = array();

		// Location and workplace always show — jobLocation is required for
		// Google-for-Jobs eligibility, so they are not owner-toggleable.
		$location = $this->location_text( $f );
		if ( '' !== $location ) {
			$rows[] = array(
				'key'   => 'location',
				'label' => __( 'Location', 'vakanssi' ),
				'value' => $location,
			);
		}

		$workplaces = JobFields::workplace_types();
		if ( isset( $workplaces[ $f['workplace'] ] ) ) {
			$rows[] = array(
				'key'   => 'workplace',
				'label' => __( 'Workplace', 'vakanssi' ),
				'value' => $workplaces[ $f['workplace'] ],
			);
		}

		// The optional fields below are gated by detail_field_visibility(), which
		// gates the matching schema property too, so page and markup agree.
		$employment = $this->employment_text( $f );
		if ( '' !== $employment && JobFields::detail_field_visible( 'employment' ) ) {
			$rows[] = array(
				'key'   => 'employment',
				'label' => __( 'Employment', 'vakanssi' ),
				'value' => $employment,
			);
		}

		// One producer for the whole candidate-facing salary string. This used to
		// be a private copy of JobFields::salary_summary() that formatted BOTH
		// ends of a range with the currency, so the job page said
		// "USD 85,000-USD 160,000 per year" while the careers listing said
		// "USD 85,000-160,000 per year" for the same job. The JSON-LD
		// baseSalary node is unaffected: it carries its own `currency` field and
		// numeric min/max, and never reads this string.
		$salary = JobFields::salary_summary( $f['salary'] );
		if ( '' !== $salary && JobFields::detail_field_visible( 'salary' ) ) {
			$rows[] = array(
				'key'   => 'salary',
				'label' => __( 'Salary', 'vakanssi' ),
				'value' => $salary,
			);
		}

		if ( '' !== $f['valid_through'] && JobFields::detail_field_visible( 'closing' ) ) {
			$ts      = JobFields::closing_timestamp( $f['valid_through'] );
			$expired = JobEligibility::closed_by_expiry( $post_id, $f['valid_through'] );
			// A date that has passed on a job `vakanssi/intake/block_expired_jobs`
			// keeps open is neither a deadline nor a closing: leave the row out.
			$kept_open = ! $expired && JobEligibility::is_expired( $f['valid_through'] );
			if ( $ts && ! $kept_open && ! ( $expired && $this->setting_on( 'expired_hide_closing_date' ) ) ) {
				// An expired job reads "Closed on"; an open one, "Closing date".
				$label  = $expired ? __( 'Closed on', 'vakanssi' ) : __( 'Closing date', 'vakanssi' );
				$rows[] = array(
					'key'   => 'closing',
					'label' => $label,
					'value' => wp_date( vakanssi_date_format(), $ts ),
				);
			}
		}

		/**
		 * Filter the visible detail rows before render. Each row is
		 * array{key: string, label: string, value: string} — add, remove,
		 * reorder or relabel them. Pairs with {@see 'vakanssi/jobs/field_visibility'}
		 * (which gates the schema in step) and {@see 'vakanssi/jobs/details_markup'}.
		 *
		 * @param array<int, array{key: string, label: string, value: string}> $rows    Detail rows.
		 * @param int                                                           $post_id Job id.
		 */
		$rows = (array) apply_filters( 'vakanssi/jobs/details_rows', $rows, $post_id );

		$html = '';
		if ( ! empty( $rows ) ) {
			$html = '<dl class="vakanssi-job-details">';
			foreach ( $rows as $row ) {
				// A callback's row: each printed value is checked like a
				// printed filter's (FilteredString), so an array is skipped.
				$label = isset( $row['label'] ) ? FilteredString::of( 'vakanssi/jobs/details_rows', $row['label'], '' ) : '';
				$value = isset( $row['value'] ) ? FilteredString::of( 'vakanssi/jobs/details_rows', $row['value'], '' ) : '';
				if ( '' === $label && '' === $value ) {
					continue;
				}
				// The salary row keeps its currency and amount on one line, the
				// same as the careers row. Only while the row still holds the
				// summary this method built: a value a details_rows callback
				// rewrote is printed as the plain text it gave.
				$value_html = ( isset( $row['key'] ) && 'salary' === $row['key'] && $value === $salary )
					? JobFields::salary_html( $f['salary'] )
					: esc_html( $value );
				$html      .= '<div class="vakanssi-detail"><dt>' . esc_html( $label ) . '</dt><dd>' . $value_html . '</dd></div>';
			}
			$html .= '</dl>';
		}

		/**
		 * Filter the final details-block markup. Return your own HTML to replace
		 * it; an empty string removes the block entirely. Every place the block
		 * is printed runs it through wp_kses() with post markup allowed, so
		 * scripts, iframes and event handlers do not survive.
		 *
		 * @param string                                                        $html    Default markup (values escaped).
		 * @param int                                                           $post_id Job id.
		 * @param array<int, array{key: string, label: string, value: string}> $rows    Rows used to build it.
		 */
		return FilteredString::of( 'vakanssi/jobs/details_markup', apply_filters( 'vakanssi/jobs/details_markup', $html, $post_id, $rows ), $html );
	}

	/**
	 * Build the apply call-to-action.
	 *
	 * At most once per job per request. Three producers reach this method — the
	 * content append below, the `[vakanssi_job_apply]` shortcode, and
	 * Elementor's Apply widget — and a page builder can easily invoke two of
	 * them: a Theme Builder Single that renders Post Content (which appends the
	 * form) *and* drops an Apply widget gets the form twice.
	 *
	 * That is a correctness bug, not untidiness. `#vakanssi-apply` is where
	 * SubmissionHandler returns an applicant after they submit, so a second copy
	 * captures the anchor; and every field id inside the form is duplicated,
	 * which breaks the label/field associations screen readers rely on.
	 *
	 * The first visible render wins, so the form appears wherever the page puts
	 * it first. Hidden passes are not counted (see render_is_visible()). The
	 * guard is static because each producer builds its own JobDetails.
	 *
	 * @param int $post_id Job id.
	 * @return string
	 */
	public function apply_html( $post_id ) {
		$post_id = (int) $post_id;

		// Checked here as well as in append_to_content(), because this method has
		// three callers and the other two ([vakanssi_job_apply] and Elementor's
		// Apply widget) can place a form on any page, for any job id. Guarding
		// only the content append would leave the write path open on exactly the
		// surfaces a page builder makes easy to build. Before the latch below, so
		// a locked job never consumes the once-per-job slot.
		if ( post_password_required( $post_id ) ) {
			return '';
		}

		// Sample content takes no applications (CaptureService::job_closed()
		// refuses them). The Elementor Apply widget reaches here with any job
		// id, so a visitor gets nothing at all and staff get the reason.
		if ( SampleJobs::is_sample( $post_id ) ) {
			return SampleJobs::viewer_is_staff()
				? '<p class="vakanssi-apply vakanssi-apply--soon">' . esc_html__( 'Sample jobs do not take applications. Post a real job to start receiving them.', 'vakanssi' ) . '</p>'
				: '';
		}

		// The Elementor editor canvas re-renders widgets in one request and must
		// keep previewing the form, or the widget looks broken while composing.
		// A hidden pass (see render_is_visible()) neither reads nor takes the
		// slot: when an SEO plugin's head render or an excerpt took it, the page
		// the candidate reads came back with no form at all.
		if ( self::render_is_visible() ) {
			if ( isset( self::$apply_rendered[ self::slot( $post_id ) ] ) && ! Builders\WidgetContext::is_elementor_edit_mode() ) {
				return '';
			}
			self::$apply_rendered[ self::slot( $post_id ) ] = true;
		}

		wp_enqueue_style( 'vakanssi-careers' );

		$f     = $this->fields->get( $post_id );
		$state = ( new JobEligibility( $this->fields ) )->apply_state( $post_id );

		if ( JobEligibility::APPLY_CLOSED === $state ) {
			return $this->closed_notice();
		}

		if ( JobEligibility::APPLY_EXTERNAL === $state ) {
			return sprintf(
				'<p class="vakanssi-apply"><a class="vakanssi-apply-button" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s<span class="screen-reader-text"> %3$s</span></a></p>',
				esc_url( $f['apply_url'] ),
				esc_html__( 'Apply for this position', 'vakanssi' ),
				esc_html__( '(opens in a new tab)', 'vakanssi' )
			);
		}

		/**
		 * Filter the internal apply markup (the intake module injects its form here).
		 *
		 * Returned unescaped: every caller that prints it runs it through
		 * wp_kses( ..., Svg::apply_form() ), so scripts, iframes and event
		 * handlers a callback returns do not survive.
		 *
		 * @param string $html    Default markup.
		 * @param int    $post_id Job id.
		 */
		$default = '<p class="vakanssi-apply vakanssi-apply--soon">' . esc_html__( 'Online applications for this position open soon.', 'vakanssi' ) . '</p>';

		// The fallback for a value that cannot be printed is the form the
		// plugin put there in THIS pass, when it did (the Intake callback
		// ignores the line above). PHP evaluates the arguments in order, so
		// take_offered_form() reads the record after the callbacks ran. A pass
		// nested inside a callback keeps the outer pass's record.
		$slot  = self::slot( $post_id );
		$outer = isset( self::$offered_form[ $slot ] ) ? self::$offered_form[ $slot ] : null;
		unset( self::$offered_form[ $slot ] );

		$html = FilteredString::of( 'vakanssi/jobs/apply_markup', apply_filters( 'vakanssi/jobs/apply_markup', $default, $post_id ), self::take_offered_form( $slot, $default, $outer ) );

		if ( ! isset( self::$apply_anchor[ self::slot( $post_id ) ] ) && self::render_is_visible() && self::is_apply_form_target( $html ) ) {
			self::$apply_anchor[ self::slot( $post_id ) ] = true;
		}

		return $html;
	}

	/**
	 * Whether apply markup carries the form target the jump link points at, as
	 * it will PRINT: every producer prints apply markup through
	 * wp_kses( Svg::strip_unsafe_elements( ... ), Svg::apply_form() ), so the
	 * check runs on that same output, read with core's tag processor rather
	 * than a pattern over the raw string. Text that only looks like the id (in a
	 * comment, a <textarea>, a removed <script type="text/template">, or a
	 * data-id attribute) does not count; an unquoted or spaced id="..." does.
	 *
	 * True when a tag's id is exactly "vakanssi-apply" and no tag carries
	 * data-hp-apply-sent (the "Application received" panel that replaces the
	 * form after a submission uses the same id). A `vakanssi/jobs/apply_markup`
	 * callback that returns its own form without that id gets no jump link.
	 *
	 * @param string $html Apply markup, unescaped.
	 * @return bool
	 */
	private static function is_apply_form_target( $html ) {
		$html = (string) $html;
		if ( false === stripos( $html, 'vakanssi-apply' ) ) {
			return false;
		}

		$tags  = new \WP_HTML_Tag_Processor( wp_kses( Svg::strip_unsafe_elements( $html ), Svg::apply_form() ) );
		$found = false;
		while ( $tags->next_tag() ) {
			if ( null !== $tags->get_attribute( 'data-hp-apply-sent' ) ) {
				return false;
			}
			if ( 'vakanssi-apply' === $tags->get_attribute( 'id' ) ) {
				$found = true;
			}
		}

		return $found;
	}

	/**
	 * The "Apply for this position" link printed under the job's title.
	 *
	 * - An external apply URL ({@see JobEligibility::apply_state()} says
	 *   external): that URL, in a new tab, like the apply button below.
	 * - Otherwise `#vakanssi-apply`, but only when the FIRST form carrying
	 *   that id on this page is this job's own: in `$apply` (the apply block
	 *   this append prints), or rendered by a visible earlier pass (a
	 *   [vakanssi_job_apply] in the body, an Apply widget above the content).
	 *   Another job's form placed first means no link, since the browser
	 *   would land on that one. careers.js scrolls there,
	 *   smoothly only without prefers-reduced-motion, and moves focus to the
	 *   form's heading; with no script it is a plain in-page jump.
	 * - Nothing otherwise: a closed job, one not taking applications yet, a
	 *   sample job, a callback's own form without that id, and the page that
	 *   shows "Application received" after a submission. A shortcut to a form
	 *   that is not there would be a dead link at the top of the page.
	 *
	 * The label is the form heading's own words, so the link reads as what it
	 * lands on.
	 *
	 * @param int    $post_id Job id.
	 * @param string $apply   The apply markup this append is about to print.
	 * @return string Markup after `vakanssi/jobs/apply_jump_markup` (the caller
	 *                escapes it), or ''.
	 */
	private function apply_jump_html( $post_id, $apply ) {
		$post_id = (int) $post_id;
		if ( SampleJobs::is_sample( $post_id ) ) {
			return '';
		}

		$html = '';
		if ( JobEligibility::APPLY_EXTERNAL === ( new JobEligibility( $this->fields ) )->apply_state( $post_id ) ) {
			$f = $this->fields->get( $post_id );

			$html = sprintf(
				'<p class="vakanssi-apply vakanssi-apply--jump"><a class="vakanssi-apply-button" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s<span class="screen-reader-text"> %3$s</span></a></p>',
				esc_url( $f['apply_url'] ),
				esc_html__( 'Apply for this position', 'vakanssi' ),
				esc_html__( '(opens in a new tab)', 'vakanssi' )
			);
		} else {
			// The first form on the page is the one `#vakanssi-apply` lands on.
			// A visible render before this one (a [vakanssi_job_apply id="..."]
			// in a widget, say) may have placed ANOTHER job's form first; then
			// this job's jump would land there, so it prints nothing. With
			// nothing recorded (a template_redirect render records nothing),
			// this append's own apply block decides.
			$first = self::$apply_anchor ? (string) array_key_first( self::$apply_anchor ) : '';
			if ( '' !== $first ? self::slot( $post_id ) === $first : self::is_apply_form_target( $apply ) ) {
				$html = sprintf(
					'<p class="vakanssi-apply vakanssi-apply--jump"><a class="vakanssi-apply-button" href="#vakanssi-apply" data-hp-apply-jump>%1$s%2$s</a></p>',
					esc_html__( 'Apply for this position', 'vakanssi' ),
					'<svg class="vakanssi-apply-jump-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 5v14M6 13l6 6 6-6"></path></svg>'
				);
			}
		}

		// No link means no form to reach: the filter is not asked to add one.
		if ( '' === $html ) {
			return '';
		}

		/**
		 * Filter the "Apply for this position" button under a job's title.
		 * Return your own HTML to replace it; an empty string removes it. The
		 * application form further down the page is not affected. It is printed
		 * through wp_kses( Svg::strip_unsafe_elements( ... ), Svg::apply_form() ),
		 * so scripts, iframes and event handlers do not survive. Not called when
		 * the page shows no button (a closed job, a sample job, the page after a
		 * submission), nor when the `hide_apply_jump` setting is on.
		 *
		 * @param string $html    Default markup (values escaped).
		 * @param int    $post_id Current job id.
		 */
		return FilteredString::of( 'vakanssi/jobs/apply_jump_markup', apply_filters( 'vakanssi/jobs/apply_jump_markup', $html, $post_id ), $html );
	}

	/**
	 * Human-readable location string for display.
	 *
	 * @param array<string, mixed> $f Job model.
	 * @return string
	 */
	private function location_text( array $f ) {
		// Countries are STORED as ISO alpha-2 because that is what the
		// JobPosting schema takes, but a candidate should not be shown our
		// storage format: the apply form further down the same page already
		// resolves these codes to names, so "Remote (GB, IE)" above
		// "United Kingdom" in the country select read as two different facts.
		// Iso::country_name() returns an unrecognised code unchanged, so a job
		// imported with something odd still shows what it has.
		if ( 'remote' === $f['workplace'] ) {
			$countries = Iso::country_names( (array) $f['remote_countries'] );
			return $countries
				? sprintf( /* translators: %s: country list. */ __( 'Remote (%s)', 'vakanssi' ), implode( ', ', $countries ) )
				: __( 'Remote', 'vakanssi' );
		}

		if ( '' !== $f['display_label'] ) {
			return $f['display_label'];
		}

		$parts = array_filter(
			array(
				$f['address']['locality'],
				$f['address']['region'],
				Iso::country_name( $f['address']['country'] ),
			)
		);

		return implode( ', ', $parts );
	}

	/**
	 * Human-readable employment-type list.
	 *
	 * @param array<string, mixed> $f Job model.
	 * @return string
	 */
	private function employment_text( array $f ) {
		$labels = JobFields::employment_types();
		$out    = array();
		foreach ( $f['employment_types'] as $type ) {
			if ( isset( $labels[ $type ] ) ) {
				$out[] = $labels[ $type ];
			}
		}

		return implode( ', ', $out );
	}

	/**
	 * The "this position is now closed" notice, with a link back to current
	 * openings when a careers page is configured.
	 *
	 * @return string
	 */
	private function closed_notice() {
		$html    = '<p class="vakanssi-apply vakanssi-apply--closed">' . esc_html__( 'This position is now closed.', 'vakanssi' );
		$careers = $this->careers_url();
		if ( '' !== $careers ) {
			// The page's only way on, so it is drawn as a button-style link
			// with a 44px target (careers.css, .vakanssi-closed-action), not
			// as a 23px inline text link.
			$html .= ' <a class="vakanssi-closed-action" href="' . esc_url( $careers ) . '">' . esc_html__( 'View current openings', 'vakanssi' ) . '</a>';
		}

		return $html . '</p>';
	}

	/**
	 * Permalink of the configured careers page, or '' when none is published.
	 *
	 * @return string
	 */
	private function careers_url() {
		$page_id = (int) vakanssi_option( 'careers_page_id', 0 );
		if ( $page_id <= 0 || 'publish' !== get_post_status( $page_id ) ) {
			return '';
		}

		return (string) get_permalink( $page_id );
	}

	/**
	 * Whether a boolean display setting is enabled.
	 *
	 * @param string $key     Setting key in `vakanssi_settings`.
	 * @param bool   $default What a site that never saved the key gets.
	 * @return bool
	 */
	private function setting_on( $key, $default = false ) {
		return ! empty( vakanssi_setting( $key, $default ) );
	}
}
