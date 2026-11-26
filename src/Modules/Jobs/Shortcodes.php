<?php
/**
 * Careers front-end shortcodes.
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
 * Provides the front-end careers surface without requiring a JS build:
 *
 *   [vakanssi_jobs]        — a filterable list of open positions.
 *   [vakanssi_job_apply]   — the per-job apply call-to-action (external link now;
 *                         the native form replaces it with the intake module).
 *
 * Gutenberg blocks wrap these once the asset build is in place.
 */
class Shortcodes {

	/**
	 * Job fields reader.
	 *
	 * @var JobFields
	 */
	private $fields;

	/**
	 * The command-bar controls, in the order they render.
	 *
	 * Rendering order is fixed rather than following the order they were asked
	 * for, so the bar's layout cannot depend on how someone typed an attribute.
	 *
	 * @var string[]
	 */
	private const BAR_CONTROLS = array( 'search', 'department', 'remote', 'sort' );

	/**
	 * How many OTHER pages careers.js may fetch for cross-page search and
	 * filtering (data-hp-page-urls). Ten pages of the default 20 is 200 roles;
	 * a longer listing gets no page addresses and no cross-page team picker,
	 * so its filters honestly cover the current page only.
	 */
	private const MAX_FETCHED_PAGES = 9;

	/**
	 * Spellings accepted for a control name, mapped to the canonical one.
	 *
	 * Just the one: the team picker filters the `department` taxonomy but is
	 * labelled "Team" everywhere a user sees it, so both words have to work.
	 * Kept deliberately minimal — every alias is undocumented surface on a
	 * frozen v1 contract that we would then owe support for.
	 *
	 * @var array<string, string>
	 */
	private const BAR_CONTROL_ALIASES = array(
		'team' => 'department',
	);

	/**
	 * Constructor.
	 *
	 * @param JobFields $fields Job fields reader.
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
		add_action( 'init', array( $this, 'register_assets' ) );
		add_filter( 'wp_script_attributes', array( $this, 'keep_careers_script_undelayed' ) );
		add_filter( 'rocket_delay_js_exclusions', array( $this, 'exclude_careers_script_from_rocket_delay' ) );
		add_shortcode( 'vakanssi_jobs', array( $this, 'render_jobs' ) );
		add_shortcode( 'vakanssi_job_apply', array( $this, 'render_apply' ) );
	}

	/**
	 * Register (not enqueue) the careers stylesheet and script.
	 *
	 * The handle is enqueued on render by the careers/job/apply surfaces. When the
	 * admin disables the front-end stylesheet we register a src-less handle instead
	 * of the file, so no CSS request is made but the existing enqueue calls stay
	 * valid no-ops.
	 *
	 * The only inline CSS the plugin attaches is its own brand-accent override
	 * (below). Operator styling is not stored or printed by the plugin at all:
	 * the Custom CSS setting was removed, and sites write their rules in core's
	 * Appearance, Customize, Additional CSS editor, which core prints itself.
	 *
	 * @return void
	 */
	public function register_assets() {
		if ( vakanssi_setting( 'disable_frontend_css', false ) ) {
			wp_register_style( 'vakanssi-careers', false, array(), VAKANSSI_VERSION );
		} else {
			wp_register_style( 'vakanssi-careers', VAKANSSI_PLUGIN_URL . 'assets/css/careers.css', array(), $this->asset_version( 'assets/css/careers.css' ) );

			// The single brand accent (Settings -> General -> Brand color) overrides
			// the careers sheet's default accent tokens for every candidate-facing
			// surface that shares them: the careers list, the job page, and the
			// application form. Attached right after the
			// sheet so its `:root` override wins. This is plugin-owned CSS; a
			// site's own rules live in core's Additional CSS, which the plugin
			// neither stores nor prints.
			wp_add_inline_style( 'vakanssi-careers', \Vakanssi\Core\Branding::inline_style() );
		}

		// Progressive-enhancement listing filters (search / team / remote). The
		// listing is fully server-rendered; with this script off the whole list
		// shows and the filter controls render but do nothing (see render_jobs()).
		wp_register_script( 'vakanssi-careers', VAKANSSI_PLUGIN_URL . 'assets/js/careers.js', array(), $this->asset_version( 'assets/js/careers.js' ), true );
	}

	/**
	 * Ask page optimizers not to hold the careers script back until the
	 * visitor first interacts with the page.
	 *
	 * The script moves keyboard and screen-reader focus to the notice an
	 * application form comes back with (sent, or what to fix). LiteSpeed
	 * Cache's "Load JS Deferred: Delayed" setting rewrites every script so it
	 * runs only on the first scroll, click or key press, and then that focus
	 * move never happens on load (QA 2026-11-23). `data-no-defer` is
	 * LiteSpeed's own opt-out for one tag; the script is small and already
	 * printed in the footer, so leaving it undelayed costs little. The
	 * attribute goes into the list core builds the tag from, so core escapes
	 * it with the rest.
	 *
	 * @param mixed $attributes The script tag's attributes.
	 * @return mixed
	 */
	public function keep_careers_script_undelayed( $attributes ) {
		if ( is_array( $attributes ) && isset( $attributes['id'] ) && 'vakanssi-careers-js' === $attributes['id'] && isset( $attributes['src'] ) ) {
			$attributes['data-no-defer'] = '1';
		}

		return $attributes;
	}

	/**
	 * The same opt-out for WP Rocket's "Delay JavaScript execution", which
	 * ignores data-no-defer and matches each exclusion as a pattern against
	 * the whole script tag (WP Rocket 3.15.6, DelayJS/HTML.php): the tag's id
	 * names this one script.
	 *
	 * @param mixed $exclusions WP Rocket's exclusion patterns.
	 * @return mixed
	 */
	public function exclude_careers_script_from_rocket_delay( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = 'vakanssi-careers-js';

		return $exclusions;
	}

	/**
	 * Cache-busting version for a bundled front-end asset: its file mtime when
	 * available, else the plugin version. This build-free plugin ships from
	 * source, so source edits must reach the browser without a version bump.
	 *
	 * @param string $relative Path relative to the plugin dir.
	 * @return string
	 */
	private function asset_version( $relative ) {
		$file = VAKANSSI_PLUGIN_DIR . $relative;

		return file_exists( $file ) ? (string) filemtime( $file ) : VAKANSSI_VERSION;
	}

	/**
	 * `[vakanssi_jobs]` shortcode: the jobs board, escaped for output.
	 *
	 * WordPress prints a shortcode's return value as is, so this is where the
	 * board leaves the plugin and where it is escaped: once, as a whole, with
	 * an allowlist built from what the board emits (tests/Integration/
	 * BoardKsesTest.php proves it lossless). That also covers what the public
	 * `vakanssi/jobs/empty_state` filter returns.
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_jobs( $atts ) {
		return wp_kses( Svg::strip_unsafe_elements( $this->board_html( $atts ) ), Svg::board() );
	}

	/**
	 * Normalise a yes/no shortcode attribute to 'true' or 'false'.
	 *
	 * Accepts the builder spellings on/off and yes/no and 0/1 besides true/false;
	 * anything else is left for wp_validate_boolean() as before.
	 *
	 * @param mixed $value    Raw attribute.
	 * @param mixed $fallback Returned unchanged when the value is none of those.
	 * @return mixed
	 */
	private static function switch_to_bool_string( $value, $fallback ) {
		$v = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		if ( in_array( $v, array( 'off', 'no', '0' ), true ) ) {
			return 'false';
		}
		if ( in_array( $v, array( 'on', 'yes', '1' ), true ) ) {
			return 'true';
		}

		return $fallback;
	}

	/**
	 * Build the jobs board markup, unescaped as a whole.
	 *
	 * Every value inside is escaped as it is built, but the result carries
	 * filter output, so a caller that prints it must run it through
	 * wp_kses( ..., Svg::board() ) itself, as render_jobs() and
	 * {@see JobsBlock::render()} do. Public for the block, which wraps the
	 * board in its own wrapper and escapes it once rather than twice.
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function board_html( $atts ) {
		$atts = shortcode_atts(
			array(
				'department'      => '',
				'location'        => '',
				'limit'           => 20,
				'orderby'         => 'date',
				'order'           => 'DESC',
				'include'         => '',
				'exclude'         => '',
				'search'          => '',
				'include_expired' => 'false',
				'show_location'   => 'true',
				'show_type'       => 'true',
				'show_workplace'  => 'true',
				'layout'          => 'list',
				'filters'         => 'true',
				'empty_message'   => '',
				'archive'         => 'false',
				'apply_button'    => '',
				'paginate'        => 'true',
			),
			$atts,
			'vakanssi_jobs'
		);

		// Page builders save yes/no switches as on/off, and the builder module
		// writes only the values that differ from its defaults, so an "off" is
		// exactly what a saved layout carries. wp_validate_boolean() reads only
		// "false" as false, which made "off" and "no" mean ON.
		foreach ( array( 'paginate', 'show_location', 'show_type', 'show_workplace', 'include_expired' ) as $switch ) {
			$atts[ $switch ] = self::switch_to_bool_string( $atts[ $switch ], $atts[ $switch ] );
		}

		// Resolve the Apply control once, not per row: unset means "follow the
		// site setting", an explicit value overrides it. Normalising here also
		// means the listing_row filter sees a settled value rather than ''.
		$atts['apply_button'] = $this->apply_button_on( $atts ) ? 'true' : 'false';

		wp_enqueue_style( 'vakanssi-careers' );
		wp_enqueue_script( 'vakanssi-careers' );

		// The plugin archive template opts in with archive="main": consume the
		// already-paginated main query instead of a second fixed-size query, so
		// /page/2/ works and the count reflects every open role.
		$use_main = wp_validate_boolean( $atts['archive'] )
			&& is_post_type_archive( JobPostType::POST_TYPE )
			&& $GLOBALS['wp_query'] instanceof \WP_Query;

		// Everywhere else the listing runs its own query, and on a static Page
		// (the wizard's page mode, a hand-placed shortcode/block, the static
		// front page) it paginates that query itself: `limit` is the page
		// size and /page/N/ selects the page. Only Pages, deliberately: on
		// single posts core's canonical redirect strips /page/N/, and on any
		// archive the URL space belongs to the main query, so a nav in either
		// place would advertise links that bounce or 404. Sites with no more
		// roles than `limit` see no change at all (the nav needs > 1 page).
		// A random order never paginates: every page would be a fresh sample,
		// so page 2 repeats and skips roles instead of continuing page 1.
		$paginated = $use_main
			|| ( wp_validate_boolean( $atts['paginate'] ) && is_page() && 'rand' !== $atts['orderby'] );
		$paged     = $paginated ? $this->current_page() : 1;

		if ( $use_main ) {
			$query = $GLOBALS['wp_query'];
		} elseif ( $paginated ) {
			$query = $this->query_jobs(
				$atts,
				array(
					'no_found_rows' => false,
					'paged'         => $paged,
				)
			);
		} else {
			$query = $this->query_jobs( $atts );
		}

		if ( ! $query->have_posts() && $paginated && ! $use_main && $paged > 1 ) {
			// Past the last page (a stale link, a hand-typed URL). This is not
			// an empty board — the roles exist, just not here. The nav needs a
			// page total, and WP_Query skips the found-rows count when a page
			// comes back empty (found_posts is 0 here), so count the listing
			// once more; a rare path, one cheap query.
			$per_page    = max( 1, (int) $query->get( 'posts_per_page' ) );
			$total_pages = (int) ceil( $this->count_matching( $atts ) / $per_page );

			if ( $total_pages > 1 ) {
				// Say so and keep the nav rather than claim there are no
				// openings. Told the true page number the nav would point
				// "Previous" at page N-1 — as dead as this one. Clamped to one
				// past the end, "Previous" is the last real page, Next is off,
				// and no range is claimed (there is nothing on this page).
				// The same shape as a full board (layout modifier, inner
				// wrapper, the nav after the board), so careers.css caps a
				// list's message and nav at the reading width here too.
				ob_start();
				printf(
					'<div class="vakanssi-jobs-board%s" data-hp-jobs-board data-vakanssi-jobs="0"><div class="vakanssi-jobs-board__inner"><p class="vakanssi-jobs-empty">%s</p></div></div>',
					'grid' === $atts['layout'] ? ' vakanssi-jobs-board--grid' : '',
					esc_html__( 'No roles on this page.', 'vakanssi' )
				);
				$this->print_pagination( $total_pages, min( $paged, $total_pages + 1 ), 0, $per_page );

				return (string) ob_get_clean();
			}

			// The listing has shrunk to a single page since that link was
			// made (or the link was always wrong): there is no nav to offer a
			// way back, so show page one — the whole listing — instead of a
			// dead end.
			$paged = 1;
			$query = $this->query_jobs(
				$atts,
				array(
					'no_found_rows' => false,
					'paged'         => 1,
				)
			);
		}

		if ( ! $query->have_posts() ) {
			$message = '' !== trim( (string) $atts['empty_message'] )
				? (string) $atts['empty_message']
				: __( 'There are no open positions right now.', 'vakanssi' );
			$default = '<p class="vakanssi-jobs-empty">' . esc_html( $message ) . '</p>';

			/**
			 * Filter the empty-state markup shown when no jobs match. Return your
			 * own HTML (e.g. a newsletter CTA). The board is printed through
			 * wp_kses( ..., Svg::board() ): post markup, inline SVG, form controls
			 * and `data-*` attributes survive; scripts, iframes and event
			 * handlers do not.
			 *
			 * @param string               $default Default empty-state markup.
			 * @param array<string, mixed> $atts    Resolved shortcode attributes.
			 */
			$empty = FilteredString::of( 'vakanssi/jobs/empty_state', apply_filters( 'vakanssi/jobs/empty_state', $default, $atts ), $default );

			// data-vakanssi-jobs marks rendered output (count included) so the
			// wizard's careers-page verification can confirm the embed works —
			// an empty list is still a working embed.
			return '<div data-vakanssi-jobs="0">' . $empty . '</div>';
		}

		$wrapper_class = 'vakanssi-jobs';
		if ( 'grid' === $atts['layout'] ) {
			$wrapper_class .= ' vakanssi-jobs--grid';
		}

		// Render the rows first so we can collect the teams present (for the
		// filter chips) before printing the toolbar above them.
		// $team_rows: how many rows each team matches, so a picker none of
		// whose teams narrows the list is not offered (see below).
		$departments = array();
		$team_rows   = array();
		$closed      = 0;
		$samples     = 0;
		ob_start();
		while ( $query->have_posts() ) {
			$query->the_post();
			if ( SampleJobs::STATUS === get_post_status() ) {
				++$samples;
			}
			$this->render_job_row( get_post(), $atts, $departments, $closed, $team_rows );
		}
		$rows  = (string) ob_get_clean();
		$count = $paginated ? (int) $query->found_posts : (int) $query->post_count;
		wp_reset_postdata();

		// $closed was tallied from this page's rows, but a paginated $count
		// spans every page. "28 roles, 3 closed" must describe one set: page
		// 1 of a listing whose closed roles all sort onto page 2 would
		// otherwise call all 28 open, and page 2 would then contradict it.
		// One extra COUNT-shaped query, only in the multi-page opt-in case
		// (the archive main query never lists closed roles — see below).
		if ( $paginated && ! $use_main && (int) $query->max_num_pages > 1 && wp_validate_boolean( $atts['include_expired'] ) ) {
			$closed = $this->closed_total( $atts, $count );
		}

		// Which controls were asked for (narrowed below to the ones that can
		// actually render here).
		$controls = $this->resolve_bar_controls( $atts );

		// A multi-page listing whose filters can reach every page: careers.js
		// fetches the other pages on first use (see assets/js/careers.js), so
		// the board carries their addresses, and the team picker offers every
		// team the listing spans rather than only the ones on this page. All
		// or nothing: past MAX_FETCHED_PAGES the filters honestly cover this
		// page only, so neither the addresses nor the extra teams are emitted
		// (a picker offering a team the filter can never reach would lie).
		$total_pages = (int) $query->max_num_pages;
		$reach_all   = $paginated
			&& $total_pages > 1
			&& ( $total_pages - 1 ) <= self::MAX_FETCHED_PAGES
			&& array_intersect( $controls, array( 'search', 'department', 'remote' ) );
		$team_total  = (int) $query->post_count;
		if ( $reach_all && in_array( 'department', $controls, true ) ) {
			list( $all, $team_rows, $team_total ) = $this->all_departments( $query, $atts, $use_main );
			$departments                          = $all + $departments;
		}
		$page_urls = $reach_all ? $this->page_urls( $total_pages, $paged ) : array();

		asort( $departments );

		// The team picker needs more than one team to be worth a control, and
		// at least one team that leaves some role out: with a parent team
		// offered beside its sub-team, a board whose roles all sit in one
		// sub-team would otherwise offer two choices that both show
		// everything. Asking for it alone on such a board must leave no bar
		// at all rather than an empty one, which reads as a stray gap.
		$narrows = false;
		foreach ( $team_rows as $matched ) {
			$narrows = $narrows || $matched < $team_total;
		}
		if ( count( $departments ) < 2 || ! $narrows ) {
			$controls = array_values( array_diff( $controls, array( 'department' ) ) );
		}
		$show_filters = ! empty( $controls );

		ob_start();
		// data-vakanssi-jobs carries the rendered count for the wizard's
		// careers-page verification (and anyone else probing the output).
		// The modifier says which layout the board holds, so the stylesheet can
		// cap a list at a reading width while a grid keeps the container's
		// (careers.css, .vakanssi-jobs-board--grid). A sibling selector cannot
		// see the list inside the board, and :has() is not everywhere yet.
		// The board keeps the box the theme or the block layout gives it; the
		// inner wrapper is what careers.css narrows to a reading width.
		printf(
			'<div class="vakanssi-jobs-board%s" data-hp-jobs-board data-vakanssi-jobs="%d"%s%s><div class="vakanssi-jobs-board__inner">',
			'grid' === $atts['layout'] ? ' vakanssi-jobs-board--grid' : '',
			(int) $count,
			$page_urls ? ' data-hp-page-urls="' . esc_attr( (string) wp_json_encode( $page_urls, JSON_UNESCAPED_SLASHES ) ) . '"' : '',
			// Filters that cover this page only (the listing is past the fetch
			// cap): careers.js words an empty result as "on this page".
			( $paginated && $total_pages > 1 && ! $reach_all && $show_filters ) ? ' data-hp-page-only' : ''
		);

		// Only staff are ever shown a sample job (SampleJobs::listing_statuses()),
		// so only staff see this: the preview has to say the samples are not
		// what visitors get.
		if ( $samples > 0 ) {
			echo wp_kses_post( SampleJobs::staff_notice( 'listing' ) );
		}

		// Command bar (search / team / remote). Progressive enhancement,
		// but the bar ships *visible* and is NOT revealed from JS: revealing it
		// from careers.js happened after first paint and pushed the whole list
		// down (a measured 0.034 CLS). It used to be hidden for no-JS visitors by
		// a noscript-wrapped style block printed here; that was dropped because the
		// wordpress.org review requires every style to go through the enqueue
		// API, which cannot express a <noscript> rule, and any JS-driven hide or
		// show would bring the layout shift back for everyone who does run JS.
		// With scripting off the bar now renders inert, which is an acceptable
		// degradation: the listing is fully server-rendered, every role is in
		// the DOM, and the controls are a native input and selects that simply
		// do nothing.
		// Sort orders the results, so it sits on the results line below with
		// the count it orders, not in this bar. In a narrow theme column it
		// used to wrap onto a row of its own here. The bar is printed only
		// when a filtering control is left for it, so a sort-only placement
		// does not leave an empty bar (and its hairline) above the count.
		$bar_controls = array_values( array_diff( $controls, array( 'sort' ) ) );
		if ( $show_filters && $bar_controls ) {
			echo '<div class="vakanssi-jobs-bar" data-hp-filters>';

			// Search — grows to own the row.
			if ( in_array( 'search', $controls, true ) ) {
				printf(
					'<label class="vakanssi-jobs-search"><span class="screen-reader-text">%1$s</span>%2$s<input type="search" class="vakanssi-jobs-searchinput" data-hp-search-input placeholder="%3$s" autocomplete="off"></label>',
					esc_html__( 'Search roles', 'vakanssi' ),
					wp_kses( $this->search_icon(), Svg::icons() ),
					esc_attr__( 'Search roles…', 'vakanssi' )
				);
			}

			// Team — a select scales past a wrapping row of chips as teams grow.
			// The >1 test already ran when $controls was narrowed above.
			if ( in_array( 'department', $controls, true ) ) {
				echo '<span class="vakanssi-jobs-select">';
				printf(
					'<select class="vakanssi-jobs-select-input" data-hp-dept-select aria-label="%s">',
					esc_attr__( 'Filter by team', 'vakanssi' )
				);
				printf( '<option value="">%s</option>', esc_html__( 'All teams', 'vakanssi' ) );
				// dir="auto": a team named in another script reads in its own
				// direction, so a long English name on a right-to-left page
				// keeps its start when the select is narrower than the name.
				foreach ( $departments as $slug => $name ) {
					printf( '<option value="%1$s" dir="auto">%2$s</option>', esc_attr( $slug ), esc_html( $name ) );
				}
				echo '</select>';
				echo wp_kses( $this->chevron_icon(), Svg::icons() );
				echo '</span>';
			}

			// Remote — an accessible toggle switch; the checkbox drives the state.
			if ( in_array( 'remote', $controls, true ) ) {
				printf(
					'<label class="vakanssi-jobs-remote"><input type="checkbox" class="vakanssi-jobs-switch-input" data-hp-remote-toggle><span class="vakanssi-jobs-switch" aria-hidden="true"><span class="vakanssi-jobs-switch-thumb"></span></span><span class="vakanssi-jobs-remote-label">%s</span></label>',
					esc_html__( 'Remote only', 'vakanssi' )
				);
			}

			echo '</div>';
		}

		// Meta line: the live open-role count (always present; works with no JS),
		// the removable active-filter chips careers.js fills in, and the sort.
		// The count and the chips share one wrapper: careers.css lays the line
		// out as two grid columns, the wrapper (where the chips wrap under the
		// count) and the sort, so the sort can never wrap onto a line of its own.
		echo '<div class="vakanssi-jobs-meta">';
		echo '<div class="vakanssi-jobs-summary">';
		// The count is a status line: careers.js rewrites it as filters run,
		// and role="status" has a screen reader announce the new number, which
		// nothing did before. Its reading direction is careers.css's job: an
		// untranslated "96 open roles" on a right-to-left page read "open
		// roles 96".
		if ( $closed > 0 ) {
			// include_expired="true" put closed roles in this list, so calling
			// every row an "open role" would be untrue on a page candidates
			// read. Disclose the closed ones instead.
			//
			// The plugin archive never reaches this branch, because
			// CareersArchive::archive_query() applies the open-jobs meta query
			// to the main query. So $closed is 0 there and the page-local
			// tally cannot disagree with the site-wide found_posts count. A
			// paginated Page listing CAN reach it, which is why $closed was
			// widened to every page above before this line.
			printf(
				'<p class="vakanssi-jobs-count" role="status" data-hp-count data-hp-count-one="%1$s" data-hp-count-many="%2$s" data-hp-count-closed-one="%3$s" data-hp-count-closed-many="%4$s">%5$s</p>',
				/* translators: %s: number of open roles. */
				esc_attr__( '%s open role', 'vakanssi' ),
				/* translators: %s: number of open roles. */
				esc_attr__( '%s open roles', 'vakanssi' ),
				/* translators: 1: total number of roles listed, 2: how many of them are closed. */
				esc_attr__( '%1$s role, %2$s closed', 'vakanssi' ),
				/* translators: 1: total number of roles listed, 2: how many of them are closed. */
				esc_attr__( '%1$s roles, %2$s closed', 'vakanssi' ),
				esc_html(
					sprintf(
						/* translators: 1: total number of roles listed, 2: how many of them are closed. */
						_n( '%1$s role, %2$s closed', '%1$s roles, %2$s closed', $count, 'vakanssi' ),
						number_format_i18n( $count ),
						number_format_i18n( $closed )
					)
				)
			);
		} else {
			printf(
				'<p class="vakanssi-jobs-count" role="status" data-hp-count data-hp-count-one="%1$s" data-hp-count-many="%2$s">%3$s</p>',
				/* translators: %s: number of open roles. */
				esc_attr__( '%s open role', 'vakanssi' ),
				/* translators: %s: number of open roles. */
				esc_attr__( '%s open roles', 'vakanssi' ),
				esc_html( sprintf( /* translators: %s: number of open roles. */ _n( '%s open role', '%s open roles', $count, 'vakanssi' ), number_format_i18n( $count ) ) )
			);
		}
		printf(
			'<div class="vakanssi-jobs-activefilters" data-hp-activefilters data-hp-remove-label="%s"></div>',
			/* translators: %s: name of the filter being cleared (a team, or "Remote only"). */
			esc_attr__( 'Clear %s filter', 'vakanssi' )
		);
		echo '</div>';

		// Sort: client-side reordering of the rendered rows. Last in the meta
		// line, so it follows the count and the chips in keyboard order, and
		// sits in the line's second column (left in RTL), level with the count.
		if ( in_array( 'sort', $controls, true ) ) {
			echo '<span class="vakanssi-jobs-select vakanssi-jobs-select--sort">';
			printf(
				'<select class="vakanssi-jobs-select-input" data-hp-sort-select aria-label="%s">',
				esc_attr__( 'Sort roles', 'vakanssi' )
			);
			printf( '<option value="newest">%s</option>', esc_html__( 'Newest', 'vakanssi' ) );
			printf( '<option value="az">%s</option>', esc_html__( 'A–Z', 'vakanssi' ) );
			printf( '<option value="team">%s</option>', esc_html__( 'By team', 'vakanssi' ) );
			echo '</select>';
			echo wp_kses( $this->chevron_icon(), Svg::icons() );
			echo '</span>';
		}
		echo '</div>';

		// $rows is already escaped: render_job_row() prints each row, the
		// public vakanssi/jobs/listing_row filter's return included, through
		// wp_kses( ..., Svg::rich() ). The outer buffer is split around it
		// (the head closes into $board_head, a fresh buffer opens for what
		// follows the rows) so $rows is concatenated, not echoed a second
		// time. The whole board is escaped again where it leaves the plugin,
		// with Svg::board(). That is rich() plus form controls, minus only
		// <object> (which post markup allows for PDF embeds), so a row keeps
		// everything it did except an <object>.
		printf( '<ul class="%s">', esc_attr( $wrapper_class ) );
		$board_head = (string) ob_get_clean();
		ob_start();
		echo '</ul>';
		printf(
			'<p class="vakanssi-jobs-noresults" data-hp-noresults-page="%s" data-hp-noresults hidden>%s</p>',
			esc_attr__( 'No roles on this page match your filters. Try another page, or clear the filters.', 'vakanssi' ),
			esc_html__( 'No roles match your filters.', 'vakanssi' )
		);

		echo '</div></div>';

		if ( $paginated ) {
			$this->print_pagination( (int) $query->max_num_pages, $paged, $count, max( 1, (int) $query->get( 'posts_per_page' ) ) );
		}

		return $board_head . $rows . (string) ob_get_clean();
	}

	/**
	 * The page of the listing being viewed, from the main query.
	 *
	 * `paged` everywhere except the static front page, where
	 * WP_Query::parse_query() moves it into `page` (and redirect_canonical()
	 * keeps /page/N/ canonical there, so that is the var to read).
	 *
	 * @return int 1-based page number.
	 */
	private function current_page() {
		return max(
			1,
			(int) get_query_var( 'paged' ),
			is_front_page() ? (int) get_query_var( 'page' ) : 0
		);
	}

	/**
	 * Print the page nav when the listing spans more than one page.
	 *
	 * Not core's numbered paginate_links(): a range readout ("Showing 21–40
	 * of 112 roles") that closes the loop with the count line above the list,
	 * "Page 2 of 6", and Previous/Next as two round arrow buttons. Says where
	 * the reader is in the roles, not in the pages; the arrows sit at the end
	 * of the row where a thumb expects them. Links are built with the same
	 * get_pagenum_link() core uses, so they resolve on Pages, the static front
	 * page and the archive alike. Past the last page (the out-of-range branch)
	 * the range is omitted, Previous leads to the last real page and Next is
	 * off.
	 *
	 * @param int $total_pages Number of pages.
	 * @param int $paged       Current page (may be total + 1 when out of range).
	 * @param int $total       Roles the listing spans (0 = no range readout).
	 * @param int $per_page    Page size.
	 * @return void
	 */
	private function print_pagination( $total_pages, $paged, $total = 0, $per_page = 20 ) {
		$total_pages = (int) $total_pages;
		if ( $total_pages < 2 ) {
			return;
		}
		$paged    = max( 1, (int) $paged );
		$per_page = max( 1, (int) $per_page );
		$total    = max( 0, (int) $total );

		$from = ( $paged - 1 ) * $per_page + 1;
		$to   = min( $paged * $per_page, $total );

		// The inner wrapper is what careers.css narrows to the list's reading
		// width; the nav itself keeps the box the theme gives it.
		echo '<nav class="vakanssi-jobs-pagination" aria-label="' . esc_attr__( 'Jobs pages', 'vakanssi' ) . '"><div class="vakanssi-jobs-pagination__inner">';

		if ( $total > 0 && $from <= $to ) {
			$range = sprintf(
				/* translators: 1: first role number on this page, 2: last role number on this page. */
				_x( '%1$s–%2$s', 'range of role numbers on this page', 'vakanssi' ),
				number_format_i18n( $from ),
				number_format_i18n( $to )
			);
			$readout = sprintf(
				/* translators: 1: range of role numbers on this page (e.g. 21–40), 2: total number of roles. Both arrive wrapped in <strong>. */
				esc_html__( 'Showing %1$s of %2$s roles', 'vakanssi' ),
				// The RANGE, not the two numbers separately. An en dash is
				// bidi-neutral and sits between two numbers, which the bidi
				// algorithm resolves at the paragraph level: under he_IL, whose
				// translation keeps the same "%1$s–%2$s" format, "1–20" rendered
				// as "20–1", so page one claimed to be showing roles 20 down to
				// 1. Isolating the two numbers INDIVIDUALLY does not fix it,
				// because two isolates are still ordered by the paragraph; the
				// range has to be one isolate whose own direction is resolved
				// from its contents. The total is a lone number and safe either
				// way, isolated too so the pair cannot drift apart later.
				'<strong><bdi>' . esc_html( $range ) . '</bdi></strong>',
				'<strong><bdi>' . esc_html( number_format_i18n( $total ) ) . '</bdi></strong>'
			);
			echo '<p class="vakanssi-jobs-pagination__range">' . wp_kses( $readout, Svg::rich() ) . '</p>';
		}

		echo '<div class="vakanssi-jobs-pagination__controls">';
		if ( $paged <= $total_pages ) {
			printf(
				'<span class="vakanssi-jobs-pagination__page">%s</span>',
				esc_html(
					sprintf(
						/* translators: 1: current page number, 2: total number of pages. */
						__( 'Page %1$s of %2$s', 'vakanssi' ),
						number_format_i18n( $paged ),
						number_format_i18n( $total_pages )
					)
				)
			);
		}
		$this->print_pagination_arrow( 'prev', $paged > 1 ? get_pagenum_link( min( $paged - 1, $total_pages ) ) : '' );
		$this->print_pagination_arrow( 'next', $paged < $total_pages ? get_pagenum_link( $paged + 1 ) : '' );
		echo '</div>';

		echo '</div></nav>';
	}

	/**
	 * One round arrow button of the page nav: a link, or an inert disabled
	 * button at the first/last page so the row keeps its shape.
	 *
	 * @param string $direction 'prev' or 'next'.
	 * @param string $url       Target, or '' when there is no such page.
	 * @return void
	 */
	private function print_pagination_arrow( $direction, $url ) {
		$label = 'prev' === $direction ? __( 'Previous page', 'vakanssi' ) : __( 'Next page', 'vakanssi' );
		$class = 'vakanssi-jobs-pagination__arrow vakanssi-jobs-pagination__arrow--' . ( 'prev' === $direction ? 'prev' : 'next' );
		$svg   = $this->pagination_arrow_svg( $direction );

		if ( '' === $url ) {
			// role="link": ARIA allows aria-label and aria-disabled only on
			// an element with a role, and a bare span has none, so the label
			// was not announced. It reads as a link that is off ("Previous
			// page, link, unavailable"), the state it shows.
			printf(
				'<span class="%1$s is-disabled" role="link" aria-disabled="true" aria-label="%2$s">%3$s</span>',
				esc_attr( $class ),
				esc_attr( $label ),
				wp_kses( $svg, Svg::icons() )
			);
			return;
		}
		printf(
			'<a class="%1$s" href="%2$s" aria-label="%3$s">%4$s</a>',
			esc_attr( $class ),
			esc_url( $url ),
			esc_attr( $label ),
			wp_kses( $svg, Svg::icons() )
		);
	}

	/**
	 * How many of the roles a paginated include_expired="true" listing spans
	 * are closed, across every page: the full total minus the same query
	 * restricted to open roles.
	 *
	 * When a callback is hooked on `vakanssi/intake/block_expired_jobs` it
	 * may keep some expired jobs open, and their rows do not say "closed"
	 * ({@see JobEligibility::closed_by_expiry()}). The expired ones are then
	 * fetched as ids (one query, plus one to prime their meta) and asked the
	 * same question, so the count and the rows agree. Without a callback the
	 * answer is the date alone and no extra query runs.
	 *
	 * @param array<string, mixed> $atts  Resolved shortcode attributes.
	 * @param int                  $total found_posts of the full listing.
	 * @return int
	 */
	private function closed_total( array $atts, $total ) {
		$open_atts                    = $atts;
		$open_atts['include_expired'] = 'false';
		$expired                      = max( 0, (int) $total - $this->count_matching( $open_atts ) );
		if ( 0 === $expired || ! has_filter( 'vakanssi/intake/block_expired_jobs' ) ) {
			return $expired;
		}

		$ids = array_map(
			'intval',
			(array) $this->query_jobs(
				$atts,
				array(
					'fields'         => 'ids',
					'posts_per_page' => -1,
					'nopaging'       => true,
					'paged'          => 1,
					'no_found_rows'  => true,
					'meta_query'     => JobFields::expired_jobs_meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the closed-jobs complement of the open-jobs clause, run only when a block_expired_jobs callback is hooked and the listing spans several pages.
				)
			)->posts
		);
		update_meta_cache( 'post', $ids );

		$closed = 0;
		foreach ( $ids as $id ) {
			if ( JobEligibility::closed_by_expiry( $id, $this->fields->closing_date( $id ) ) ) {
				++$closed;
			}
		}

		return $closed;
	}

	/**
	 * Every team the whole listing spans, across all pages.
	 *
	 * The per-page render only sees this page's rows; on a multi-page listing
	 * the picker built from those alone would hide teams that happen to sort
	 * onto later pages. One id-only query over the same selection, then the
	 * terms attached to those ids, with their parent teams, as each row
	 * carries them ({@see self::job_teams()}).
	 *
	 * @param \WP_Query            $query    The listing's query (this page).
	 * @param array<string, mixed> $atts     Resolved shortcode attributes.
	 * @param bool                 $use_main Whether $query is the archive main query.
	 * @return array{0: array<string, string>, 1: array<string, int>, 2: int} Teams (slug => name), roles per team, roles in all.
	 */
	private function all_departments( \WP_Query $query, array $atts, $use_main ) {
		$overrides = array(
			'fields'         => 'ids',
			'posts_per_page' => -1,
			// The main query's vars carry an explicit nopaging=false, which
			// -1 alone would not override (LIMIT 0, -1); say it outright.
			'nopaging'       => true,
			'paged'          => 1,
			'no_found_rows'  => true,
		);
		if ( $use_main ) {
			$vars = array_merge( (array) $query->query_vars, $overrides );
			$ids  = ( new \WP_Query( $vars ) )->posts;
		} else {
			$ids = $this->query_jobs( $atts, $overrides )->posts;
		}
		$ids = array_map( 'intval', (array) $ids );
		if ( ! $ids ) {
			return array( array(), array(), 0 );
		}
		$terms = wp_get_object_terms( $ids, JobTaxonomies::DEPARTMENT, array( 'fields' => 'all_with_object_id' ) );
		$by_id = array();
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				$by_id[ (int) $term->object_id ][] = $term;
			}
		}
		$teams = array();
		$rows  = array();
		foreach ( $by_id as $job_terms ) {
			$job_teams = $this->job_teams( $job_terms );
			$teams    += $job_teams;
			foreach ( array_keys( $job_teams ) as $slug ) {
				$rows[ $slug ] = ( $rows[ $slug ] ?? 0 ) + 1;
			}
		}
		return array( $teams, $rows, count( $ids ) );
	}

	/**
	 * The teams a job is listed under (slug => name): each department it is
	 * in and every parent of those.
	 *
	 * The `department` attribute's tax query includes sub-teams and matches
	 * any of a job's teams, so `department="engineering"` lists the Backend
	 * sub-team's roles and a role in Engineering and Sales alike. A row
	 * carries these, and careers.js matches the picker against any of them,
	 * so picking a team shows what that attribute would list.
	 *
	 * @param \WP_Term[] $terms The job's department terms.
	 * @return array<string, string>
	 */
	private function job_teams( array $terms ) {
		$teams = array();
		foreach ( $terms as $term ) {
			$teams[ $term->slug ] = $term->name;
			foreach ( get_ancestors( (int) $term->term_id, JobTaxonomies::DEPARTMENT, 'taxonomy' ) as $ancestor_id ) {
				$ancestor = get_term( (int) $ancestor_id, JobTaxonomies::DEPARTMENT );
				if ( $ancestor instanceof \WP_Term ) {
					$teams[ $ancestor->slug ] = $ancestor->name;
				}
			}
		}
		return $teams;
	}

	/**
	 * The listing's page addresses in page order, with `null` in the slot of
	 * the page being viewed, for careers.js to fetch the others when a visitor
	 * filters a multi-page listing (the null slot tells it where this page's
	 * own rows belong, so results keep date order across pages). Built with
	 * the same get_pagenum_link() core's paginate_links() uses, so they match
	 * the nav on Pages, the static front page and the archive alike.
	 *
	 * @param int $total_pages Number of pages.
	 * @param int $current     Page being viewed.
	 * @return array<int, string|null>
	 */
	private function page_urls( $total_pages, $current ) {
		$urls = array();
		for ( $n = 1; $n <= $total_pages; $n++ ) {
			$urls[] = $n === (int) $current ? null : get_pagenum_link( $n, false );
		}
		return $urls;
	}

	/**
	 * How many jobs the listing's query matches in total, independent of the
	 * page being viewed. The same query_jobs() build (so the
	 * `vakanssi/jobs/query_args` filter applies), shrunk to a one-row id
	 * fetch with the found-rows count switched on.
	 *
	 * @param array<string, mixed> $atts Resolved shortcode attributes.
	 * @return int
	 */
	private function count_matching( array $atts ) {
		$probe = $this->query_jobs(
			$atts,
			array(
				'no_found_rows'  => false,
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'paged'          => 1,
			)
		);

		return (int) $probe->found_posts;
	}

	/**
	 * Which command-bar controls this board should render.
	 *
	 * `filters` started life as a boolean and still honours every spelling of
	 * one; it now also accepts a comma-separated list so a placement can keep
	 * the search box and drop the sort, say. Unrecognised names are dropped
	 * rather than fatal — a typo should cost you one control, not the page.
	 *
	 * A value that yields *no* recognised name falls back to the whole bar,
	 * which is what keeps this backwards compatible. Before 0.29.0 the value
	 * went through wp_validate_boolean(), so every non-empty string except
	 * "false"/"0" meant "show the bar" — `filters="y"` and `filters="enabled"`
	 * are both out there in published shortcodes. Parsing those as a list of
	 * unknown names and rendering nothing would silently strip the bar from
	 * pages that have shown it for versions. It also honours what the docs
	 * promise: `filters="serach"` costs you a typo, not the page.
	 *
	 * @param array<string, mixed> $atts Resolved shortcode attributes.
	 * @return string[] Canonical control names, in render order.
	 */
	private function resolve_bar_controls( array $atts ) {
		$raw = strtolower( trim( (string) ( isset( $atts['filters'] ) ? $atts['filters'] : 'true' ) ) );

		if ( in_array( $raw, array( 'true', '1', 'yes', 'on', 'all' ), true ) ) {
			$controls = self::BAR_CONTROLS;
		} elseif ( '' === $raw || in_array( $raw, array( 'false', '0', 'no', 'off', 'none' ), true ) ) {
			$controls = array();
		} else {
			$controls = $this->canonical_bar_controls( explode( ',', $raw ) );

			// Nothing recognised: treat it as the legacy truthy string it
			// probably is, not as a request for an empty bar.
			if ( ! $controls ) {
				$controls = self::BAR_CONTROLS;
			}
		}

		/**
		 * Filters which command-bar controls a jobs board renders.
		 *
		 * Receives the list resolved from the `filters` attribute, in render
		 * order, and may add or remove any of `search`, `department`, `remote`,
		 * `sort`. Return an empty array to drop the bar entirely. The return
		 * value is re-sanitised against the known names, so an unexpected value
		 * can never reach markup.
		 *
		 * @param string[]             $controls Canonical control names, in render order.
		 * @param array<string, mixed> $atts     Resolved shortcode attributes.
		 */
		$controls = apply_filters( 'vakanssi/jobs/bar_controls', $controls, $atts );

		return $this->canonical_bar_controls( (array) $controls );
	}

	/**
	 * Reduce arbitrary control names to the known set, in render order.
	 *
	 * Also the guard on the public filter's return value, so it has to cope with
	 * anything a callback might hand back — nested arrays, objects, markup.
	 *
	 * @param array<int|string, mixed> $names Candidate control names.
	 * @return string[] Canonical names, deduplicated, in render order.
	 */
	private function canonical_bar_controls( array $names ) {
		$wanted = array();

		foreach ( $names as $name ) {
			if ( ! is_scalar( $name ) ) {
				continue;
			}

			$name = strtolower( trim( (string) $name ) );
			if ( isset( self::BAR_CONTROL_ALIASES[ $name ] ) ) {
				$name = self::BAR_CONTROL_ALIASES[ $name ];
			}

			if ( in_array( $name, self::BAR_CONTROLS, true ) ) {
				$wanted[ $name ] = true;
			}
		}

		// Intersect against the constant rather than returning $wanted's own
		// order: render order is ours to decide, not the caller's.
		$ordered = array_filter(
			self::BAR_CONTROLS,
			static function ( $control ) use ( $wanted ) {
				return isset( $wanted[ $control ] );
			}
		);

		return array_values( $ordered );
	}

	/**
	 * Inline magnifier icon for the listing search field (never an emoji, so it
	 * renders and themes consistently). Decorative.
	 *
	 * @return string
	 */
	private function search_icon() {
		return '<svg class="vakanssi-jobs-searchicon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" aria-hidden="true" focusable="false"><circle cx="11" cy="11" r="7.5"></circle><path d="M21 21l-4.2-4.2"></path></svg>';
	}

	/**
	 * Decorative chevron for the pagination's arrow buttons. An SVG rather than
	 * a text arrow so it mirrors under RTL (see careers.css) and sits on the
	 * button's centre in every theme font.
	 *
	 * @param string $direction 'prev' or 'next'.
	 * @return string
	 */
	private function pagination_arrow_svg( $direction ) {
		$path = 'prev' === $direction ? 'M15 18l-6-6 6-6' : 'M9 6l6 6-6 6';

		return '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="' . $path . '"></path></svg>';
	}

	/**
	 * Inline chevron for the styled team/sort selects (the native arrow is hidden
	 * so the control matches the rest of the toolbar). Decorative.
	 *
	 * @return string
	 */
	private function chevron_icon() {
		return '<svg class="vakanssi-jobs-select-chevron" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 9l6 6 6-6"></path></svg>';
	}

	/**
	 * Render the apply call-to-action for a single job.
	 *
	 * Delegates to {@see JobDetails} so the CTA, accessibility, and expired-job
	 * handling stay consistent with the auto-appended single-job block.
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_apply( $atts ) {
		$atts = shortcode_atts( array( 'id' => 0 ), $atts, 'vakanssi_job_apply' );

		$post_id = absint( $atts['id'] );
		if ( ! $post_id && is_singular( JobPostType::POST_TYPE ) ) {
			$post_id = (int) get_queried_object_id();
		}
		if ( ! $post_id || JobPostType::POST_TYPE !== get_post_type( $post_id ) || 'publish' !== get_post_status( $post_id ) ) {
			return '';
		}

		// apply_html() ends in the public vakanssi/jobs/apply_markup filter
		// (the native form arrives through it), and WordPress prints what a
		// shortcode returns as is: escape it here, with the allowlist
		// tests/Integration/ApplyFormKsesTest.php proves lossless.
		return wp_kses( Svg::strip_unsafe_elements( ( new JobDetails( $this->fields ) )->apply_html( $post_id ) ), Svg::apply_form() );
	}

	/**
	 * Build the jobs WP_Query from shortcode attributes.
	 *
	 * @param array<string, mixed> $atts      Attributes.
	 * @param array<string, mixed> $overrides Query args layered over the
	 *                                        assembled ones before the
	 *                                        `vakanssi/jobs/query_args` filter
	 *                                        (pagination: no_found_rows/paged).
	 * @return \WP_Query
	 */
	private function query_jobs( array $atts, array $overrides = array() ) {
		$args = array(
			'post_type'      => JobPostType::POST_TYPE,
			// Published jobs; for staff also the setup wizard's sample jobs,
			// so the owner can see what the careers page looks like. A
			// visitor never gets the sample status (SampleJobs), and the
			// board says so to staff whenever it lists one.
			'post_status'    => SampleJobs::listing_statuses(),
			'posts_per_page' => max( 1, min( 100, (int) $atts['limit'] ) ),
			'no_found_rows'  => true,
			// A password-protected job is published but not public, and a
			// listing has no per-visitor unlock to offer: core even prefixes
			// its title, so the row read "Protected: Head of Finance" on a
			// careers page while its salary and location rendered in full
			// beside it. Excluded outright rather than rendered blank. The
			// archive main query (CareersArchive::archive_query()) and the
			// "Other open roles" query (JobDetails::related_html()) carry the
			// same clause; all three have to, or the ones that do not become
			// the leak.
			'has_password'   => false,
		);

		$args = array_merge( $args, $this->order_args( $atts ) );

		// Exclude expired jobs (no closing date, or one today or later in site
		// timezone) unless the caller explicitly opts in with include_expired.
		if ( ! wp_validate_boolean( $atts['include_expired'] ) ) {
			$args['meta_query'] = JobFields::open_jobs_meta_query(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the open-jobs clause (JobFields::open_jobs_meta_query()) that hides jobs past their closing date; listing pages are capped at 100 posts, and all_departments() reuses it as an ids-only query.
		}

		$include = array_filter( array_map( 'absint', explode( ',', (string) $atts['include'] ) ) );
		if ( $include ) {
			$args['post__in'] = $include;
		}
		$exclude = array_filter( array_map( 'absint', explode( ',', (string) $atts['exclude'] ) ) );
		if ( $exclude ) {
			$args['post__not_in'] = $exclude;
		}
		if ( '' !== trim( (string) $atts['search'] ) ) {
			$args['s'] = sanitize_text_field( (string) $atts['search'] );
		}

		$tax_query = array();
		if ( '' !== $atts['department'] ) {
			$tax_query[] = array(
				'taxonomy' => JobTaxonomies::DEPARTMENT,
				'field'    => 'slug',
				'terms'    => array_map( 'sanitize_title', explode( ',', $atts['department'] ) ),
			);
		}
		if ( '' !== $atts['location'] ) {
			$tax_query[] = array(
				'taxonomy' => JobTaxonomies::LOCATION,
				'field'    => 'slug',
				'terms'    => array_map( 'sanitize_title', explode( ',', $atts['location'] ) ),
			);
		}
		if ( $tax_query ) {
			$args['tax_query'] = $tax_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- department and location filters from the shortcode attributes (sanitize_title()d slugs); listing pages are capped at 100 posts, and all_departments() reuses it as an ids-only query.
		}

		$args = array_merge( $args, $overrides );

		/**
		 * Filter the WP_Query arguments for the [vakanssi_jobs] listing. Lets
		 * developers change ordering, add meta/tax filters, override expiration, etc.
		 *
		 * @param array<string, mixed> $args The assembled query arguments.
		 * @param array<string, mixed> $atts Resolved shortcode attributes.
		 */
		$args = (array) apply_filters( 'vakanssi/jobs/query_args', $args, $atts );

		return new \WP_Query( $args );
	}

	/**
	 * Resolve the orderby/order query args from a whitelist (never trust raw input).
	 *
	 * @param array<string, mixed> $atts Attributes.
	 * @return array<string, mixed>
	 */
	private function order_args( array $atts ) {
		$allowed = array( 'date', 'title', 'menu_order', 'rand' );
		$orderby = in_array( $atts['orderby'], $allowed, true ) ? $atts['orderby'] : 'date';
		$order   = 'ASC' === strtoupper( (string) $atts['order'] ) ? 'ASC' : 'DESC';

		if ( 'rand' === $orderby ) {
			return array( 'orderby' => 'rand' );
		}
		if ( 'date' === $orderby ) {
			// Deterministic tiebreaker, honoring the requested direction.
			return array(
				'orderby' => array(
					'date' => $order,
					'ID'   => $order,
				),
			);
		}

		return array(
			'orderby' => $orderby,
			'order'   => $order,
		);
	}

	/**
	 * Render a single job row in the listing.
	 *
	 * @param \WP_Post             $post Job post.
	 * @param array<string, mixed> $atts Resolved shortcode attributes.
	 * @return void
	 */
	private function render_job_row( $post, array $atts, array &$departments = array(), &$closed = 0, array &$team_rows = array() ) {
		$f          = $this->fields->get( $post->ID );
		$employment = JobFields::employment_types();
		// The same answer the row's Apply control and the job page get
		// (JobEligibility::apply_state()): an expired job that
		// `vakanssi/intake/block_expired_jobs` keeps open is not closed.
		$is_closed = JobEligibility::closed_by_expiry( $post->ID, $f['valid_through'] );

		if ( $is_closed ) {
			++$closed;
		}

		// The first assigned team is the row's eyebrow (and data-hp-dept, kept
		// for custom code that reads it). The team picker matches every team
		// the job is listed under (data-hp-depts, see job_teams()).
		$dept_name = '';
		$dept_slug = '';
		$teams     = array();
		$terms     = get_the_terms( $post, JobTaxonomies::DEPARTMENT );
		if ( is_array( $terms ) && ! empty( $terms ) ) {
			$dept_name    = $terms[0]->name;
			$dept_slug    = $terms[0]->slug;
			$teams        = $this->job_teams( $terms );
			$departments += $teams;
			foreach ( array_keys( $teams ) as $slug ) {
				$team_rows[ $slug ] = ( $team_rows[ $slug ] ?? 0 ) + 1;
			}
		}

		// Remote/hybrid badge -- on-site intentionally renders no chip (the
		// location already says where; labeling every office job "On-site" is
		// noise).
		$workplace_label = '';
		if ( wp_validate_boolean( $atts['show_workplace'] ) && in_array( $f['workplace'], array( 'remote', 'hybrid' ), true ) ) {
			$workplace_types = JobFields::workplace_types();
			$workplace_label = isset( $workplace_types[ $f['workplace'] ] ) ? $workplace_types[ $f['workplace'] ] : '';
		}

		$location  = $this->row_location( $f, '' !== $workplace_label );
		$is_remote = 'remote' === $f['workplace'];

		// Settings, Jobs & Careers, "Job detail fields to show" is a site-wide
		// answer to "may candidates see this fact", not a job-page-only one. It
		// already gated the details block and the JobPosting structured data;
		// the listing ignored it, so unchecking Salary hid the figure on the one
		// page that discusses the role and kept it on the row every visitor
		// scans. Same map, same key, so the three surfaces cannot disagree.
		$salary = JobFields::detail_field_visible( 'salary' )
			? JobFields::salary_summary( $f['salary'] )
			: '';

		$type = '';
		if ( JobFields::detail_field_visible( 'employment' ) ) {
			foreach ( $f['employment_types'] as $t ) {
				if ( isset( $employment[ $t ] ) ) {
					$type = $employment[ $t ];
					break; // One employment label is enough in the compact list.
				}
			}
		}

		// Fact chips, each in its own span for reliable RTL rendering. The
		// workplace badge comes first -- it takes over the visual slot the
		// remote location label used to own.
		$facts = '';
		// A sample job only ever reaches a staff preview; mark the row so it
		// cannot be mistaken for a real opening there.
		if ( SampleJobs::STATUS === $post->post_status ) {
			$facts .= '<span class="vakanssi-job-fact">' . esc_html__( 'Sample', 'vakanssi' ) . '</span>';
		}
		if ( '' !== $workplace_label ) {
			$facts .= sprintf(
				'<span class="vakanssi-job-fact vakanssi-job-fact--workplace%1$s">%2$s</span>',
				$is_remote ? ' vakanssi-job-fact--remote' : '',
				esc_html( $workplace_label )
			);
		}
		if ( wp_validate_boolean( $atts['show_location'] ) && '' !== $location ) {
			$facts .= sprintf(
				'<span class="vakanssi-job-fact%1$s">%2$s</span>',
				// The workplace chip above already owns the --remote accent once
				// it has rendered; keep it on the location chip only in the old
				// (show_workplace="no") case, where it is the sole "Remote" cue.
				( $is_remote && '' === $workplace_label ) ? ' vakanssi-job-fact--remote' : '',
				esc_html( $location )
			);
		}
		if ( wp_validate_boolean( $atts['show_type'] ) && '' !== $type ) {
			$facts .= '<span class="vakanssi-job-fact">' . esc_html( $type ) . '</span>';
		}
		if ( '' !== $salary ) {
			// salary_html() escapes both halves and keeps the currency and the
			// amount together on one line (see JobFields::salary_parts()).
			$facts .= '<span class="vakanssi-job-fact vakanssi-job-fact--salary">' . JobFields::salary_html( $f['salary'] ) . '</span>';
		}

		// The optional Apply control owns the right-hand column when it renders,
		// and the chevron gives up its slot: two "go" affordances in one row is
		// clutter. It renders as a *sibling* of the row link below, never inside
		// it, because an <a> within an <a> is invalid and breaks keyboard nav.
		$apply_html = wp_validate_boolean( $atts['apply_button'] )
			? $this->apply_control( $post, $f )
			: '';
		$go_html    = '' !== $apply_html
			? ''
			: '<span class="vakanssi-job-go" aria-hidden="true">' . $this->row_chevron() . '</span>';

		// One quiet meta line under the title; a chevron in its own fixed column
		// so it can never wrap. Team, title and meta all stack in the main column.
		$meta_html = '' !== $facts ? '<span class="vakanssi-job-meta">' . $facts . '</span>' : '';
		$main_html = ( '' !== $dept_name ? '<span class="vakanssi-job-dept">' . esc_html( $dept_name ) . '</span>' : '' )
			. '<span class="vakanssi-job-title">' . esc_html( get_the_title( $post ) ) . '</span>'
			. $meta_html;

		// Lowercased haystack for the client-side search filter (careers.js).
		$search = strtolower( trim( wp_strip_all_tags( get_the_title( $post ) . ' ' . implode( ' ', $teams ) . ' ' . $location . ' ' . $type . ' ' . $workplace_label ) ) );

		$row_html = sprintf(
			'<li class="vakanssi-job%1$s" data-hp-dept="%2$s" data-hp-depts="%10$s" data-hp-remote="%3$s"%4$s data-hp-search="%5$s"><a class="vakanssi-job-link" href="%6$s"><span class="vakanssi-job-main">%7$s</span>%8$s</a>%9$s</li>',
			'' !== $apply_html ? ' vakanssi-job--apply' : '',
			esc_attr( $dept_slug ),
			$is_remote ? '1' : '0',
			$is_closed ? ' data-hp-closed="1"' : '',
			esc_attr( $search ),
			esc_url( (string) get_permalink( $post ) ),
			$main_html,
			$go_html,
			$apply_html,
			esc_attr( implode( ' ', array_keys( $teams ) ) )
		);

		/**
		 * Filter the markup for a single job row in the listing. Return your own
		 * HTML to add fields, change classes, or restructure. The result is
		 * printed through wp_kses( ..., Svg::rich() ): post markup, inline SVG
		 * and `data-*` attributes survive; scripts, event handlers, <form>,
		 * <input> and <select> do not. The board around the rows is then
		 * printed through wp_kses( ..., Svg::board() ), which also drops <object>.
		 *
		 * @param string               $row_html Default row markup (values escaped).
		 * @param \WP_Post             $post     The job post.
		 * @param array<string, mixed> $atts     Resolved shortcode attributes.
		 */
		echo wp_kses( Svg::strip_unsafe_elements( FilteredString::of( 'vakanssi/jobs/listing_row', apply_filters( 'vakanssi/jobs/listing_row', $row_html, $post, $atts ), $row_html ) ), Svg::rich() );
	}

	/**
	 * Whether the listing should carry a per-row Apply control.
	 *
	 * Unset attribute means "follow the site setting", which is what the plugin
	 * archive template needs: it renders `[vakanssi_jobs archive="main"]` with no
	 * attribute surface, so a site owner on archive mode has no other lever.
	 *
	 * @param array<string, mixed> $atts Resolved shortcode attributes.
	 * @return bool
	 */
	private function apply_button_on( array $atts ) {
		$raw = trim( (string) $atts['apply_button'] );

		if ( '' === $raw ) {
			return (bool) vakanssi_setting( 'careers_apply_button', false );
		}

		return wp_validate_boolean( $raw );
	}

	/**
	 * The per-row Apply control, or '' when the job cannot be applied to.
	 *
	 * Reads {@see JobEligibility::apply_state()} rather than deciding for itself,
	 * so this control and the job page's apply CTA can never disagree. Returning
	 * '' for the closed and not-yet-open states is the point: offering Apply on a
	 * job whose page says applications are closed spends the employer's
	 * credibility, and the candidate's time, for nothing.
	 *
	 * @param \WP_Post             $post Job post.
	 * @param array<string, mixed> $f    Job model.
	 * @return string
	 */
	private function apply_control( $post, array $f ) {
		$state = ( new JobEligibility( $this->fields ) )->apply_state( $post->ID );

		/* translators: %s: job title. Screen-reader suffix on a listing's Apply link, which reads "Apply for Senior Developer". */
		$named = sprintf( __( 'for %s', 'vakanssi' ), get_the_title( $post ) );

		if ( JobEligibility::APPLY_EXTERNAL === $state ) {
			return sprintf(
				'<a class="vakanssi-job-apply" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s<span class="screen-reader-text"> %3$s %4$s</span>%5$s</a>',
				esc_url( $f['apply_url'] ),
				esc_html__( 'Apply', 'vakanssi' ),
				esc_html( $named ),
				esc_html__( '(opens in a new tab)', 'vakanssi' ),
				'<svg class="vakanssi-job-apply-ext" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M7 17L17 7M9 7h8v8"></path></svg>'
			);
		}

		if ( JobEligibility::APPLY_FORM === $state ) {
			return sprintf(
				'<a class="vakanssi-job-apply" href="%1$s">%2$s<span class="screen-reader-text"> %3$s</span></a>',
				esc_url( (string) get_permalink( $post ) . '#vakanssi-apply' ),
				esc_html__( 'Apply', 'vakanssi' ),
				esc_html( $named )
			);
		}

		return '';
	}

	/**
	 * The row's "go" chevron glyph.
	 *
	 * @return string
	 */
	private function row_chevron() {
		return '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 6l6 6-6 6"></path></svg>';
	}

	/**
	 * Compact location label for a listing row.
	 *
	 * @param array<string, mixed> $f                 Job model.
	 * @param bool                 $has_workplace_chip Whether a workplace badge already rendered for this row.
	 * @return string
	 */
	private function row_location( array $f, $has_workplace_chip = false ) {
		// With no workplace chip shown, "Remote" doubles as the location label
		// (the pre-0.27 behavior); with the chip on, the chip owns that word and
		// the location shows the real place, if any.
		if ( 'remote' === $f['workplace'] && ! $has_workplace_chip ) {
			return __( 'Remote', 'vakanssi' );
		}
		if ( '' !== $f['display_label'] ) {
			return $f['display_label'];
		}

		// Country codes are storage, not copy. See JobDetails::location_text().
		return implode(
			', ',
			array_filter(
				array(
					$f['address']['locality'],
					Iso::country_name( $f['address']['country'] ),
				)
			)
		);
	}
}
