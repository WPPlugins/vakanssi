<?php
/**
 * Recruiter dashboard (command center) renderer.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Admin;

use Vakanssi\Database\Repositories\ApplicationRepository;
use Vakanssi\Database\Repositories\InterviewRepository;
use Vakanssi\Modules\Intake\CaptureService;
use Vakanssi\Modules\Pipeline\ApplicationShape;
use Vakanssi\Modules\Pipeline\DashboardFunnel;
use Vakanssi\Modules\Pipeline\InboxPage;
use Vakanssi\Modules\Pipeline\PipelineStats;
use Vakanssi\Modules\Pipeline\StageService;
use Vakanssi\Support\JobTitle;
use Vakanssi\Support\Svg;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the recruiter "command center" on the Hiring HQ screen: a "needs you
 * today" queue row, a pipeline funnel, a per-job snapshot, a recent-activity
 * feed and the upcoming interviews. Server-rendered (no JS charting), built on
 * the `--vakanssi-*` admin tokens. Interviews switched off says so and points
 * at the switch (see {@see module_off_card()}). The data comes from
 * `PipelineStats`.
 */
final class RecruiterDashboard {

	const AGING_DAYS = 7;

	/**
	 * Wait, in days, at which a queue is late rather than merely aging.
	 */
	const LATE_DAYS = 14;

	/**
	 * How long a published role may attract nobody before it is worth flagging.
	 */
	const QUIET_JOB_DAYS = 14;

	/**
	 * How many per-job rows show before the "Show all" collapse kicks in.
	 */
	const PER_JOB_VISIBLE = 5;

	/**
	 * Module registry (for `is_active()` gating).
	 *
	 * @var object
	 */
	private $modules;

	/**
	 * Pipeline stats.
	 *
	 * @var PipelineStats
	 */
	private $stats;

	/**
	 * Pipeline stages, resolved once for this render.
	 *
	 * `StageService` caches per instance, so the "Offers out" tile building its
	 * own and `PipelineStats` building another meant the same six template rows
	 * were read twice on every render. One instance, handed to both.
	 *
	 * Deliberately NOT a shared service in the container: `flush_cache()` is
	 * private and only clears the instance a write went through (see its
	 * docblock), so an instance that outlived a stage save made elsewhere would
	 * serve pre-save rows. This one lives for one read-only render, and nothing
	 * writes stages during it.
	 *
	 * @var StageService
	 */
	private $stages;

	/**
	 * Constructor.
	 *
	 * Both collaborators are injectable so the screen around this one can hand
	 * over what it has already built rather than paying for it twice:
	 * `Admin::render_dashboard()` asks `PipelineStats` for the active total
	 * before this class exists, to decide whether the setup checklist starts
	 * collapsed, and PipelineStats memoizes per instance, so a second instance
	 * re-ran that aggregate over the whole applications table for an answer the
	 * first one already had. A caller passing `$stats` should have built it with
	 * the same `$stages`; both together or neither.
	 *
	 * @param object             $modules Module registry exposing `is_active( $id )`.
	 * @param StageService|null  $stages  Stage service (defaults to a fresh one).
	 * @param PipelineStats|null $stats   Pipeline stats (defaults to one sharing `$stages`).
	 */
	public function __construct( $modules, ?StageService $stages = null, ?PipelineStats $stats = null ) {
		$this->modules = $modules;
		$this->stages  = $stages ? $stages : new StageService();
		$this->stats   = $stats ? $stats : new PipelineStats( null, $this->stages );
	}

	/**
	 * Render the whole command center.
	 *
	 * @return void
	 */
	public function render() {
		$per_job = $this->stats->per_job_detail();
		$active  = $this->stats->active_total();

		echo '<div class="vakanssi-dash">';

		$this->render_today( $active );
		echo '<section class="vakanssi-band">';
		$this->render_funnel();                           // "Pipeline" stage snapshot.
		echo '</section>';

		echo '<section class="vakanssi-band vakanssi-two"><div>';
		$this->render_per_job( $per_job );
		echo '</div><div>';
		$this->render_activity();
		$this->render_interviews();
		echo '</div></section>';

		echo '</div>';
	}

	/**
	 * A chip naming the population a band counted.
	 *
	 * Two counts on one screen can cover different periods ("All time" next to
	 * a shorter window), and without a label the reader has nothing to reconcile
	 * them with.
	 *
	 * @param string $label Scope description.
	 * @return string Escaped markup.
	 */
	private function scope_chip( $label ) {
		return '<span class="vakanssi-scope-chip">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Open a dashboard content card that mirrors the Settings card chrome
	 * (`SettingsUi::card_open()`): a 36px rounded icon tile holding an inline SVG,
	 * then the title and an optional one-line description, over a padded body.
	 * Reuses the shared `hp-set-card*` classes so Hiring HQ reads as the same
	 * product as the Settings screen.
	 *
	 * @param string                           $icon        Icon key (see SettingsUi::icon()).
	 * @param string                           $title       Card title.
	 * @param string                           $desc        Optional one-line description.
	 * @param array<int, array<string, mixed>> $actions Optional right-aligned header actions.
	 * @param int                              $level       Heading level for the card title (default 2).
	 * @return void
	 */
	private function hq_card_open( $icon, $title, $desc = '', $actions = array(), $level = 2 ) {
		echo '<section class="hp-set-card">';
		echo '<header class="hp-set-card__head">';
		printf(
			'<span class="hp-set-card__icon">%s</span>',
			wp_kses( SettingsUi::icon( $icon ), Svg::icons() )
		);
		echo '<span class="hp-set-card__meta">';
		printf( '<h%1$d class="hp-set-card__title">%2$s</h%1$d>', (int) $level, esc_html( $title ) );
		if ( '' !== $desc ) {
			printf( '<p class="hp-set-card__desc">%s</p>', esc_html( $desc ) );
		}
		echo '</span>';
		SettingsUi::render_actions( is_array( $actions ) ? $actions : array() );
		echo '</header>';
		echo '<div class="hp-set-card__body">';
	}

	/**
	 * Close a dashboard content card opened with {@see hq_card_open()}.
	 *
	 * @return void
	 */
	private function hq_card_close() {
		echo '</div></section>';
	}

	/**
	 * KPI hero row.
	 *
	 * @param int $active Total active applications.
	 * @return void
	 */
	private function render_today( $active ) {
		// One row of queues, replacing a KPI strip and an attention band that
		// printed the same numbers twice: "42 Unviewed / not opened yet" sat
		// directly above "Needs your review / 42 / new applicants nobody has
		// opened yet". Every tile here is a queue with its aging and the action
		// that clears it, so the first click is above the fold.
		echo '<div class="vakanssi-band-head-row">';
		echo '<h2 class="vakanssi-band-head">' . esc_html__( 'Today', 'vakanssi' ) . '</h2>';
		echo wp_kses_post( $this->scope_chip( __( 'Right now', 'vakanssi' ) ) );
		echo '</div>';

		echo '<div class="vakanssi-queues">';

		$unviewed = $this->stats->unviewed();
		$this->queue_tile(
			array(
				'label'  => __( 'Unviewed', 'vakanssi' ),
				'value'  => $unviewed,
				'sub'    => $this->waiting_line( $this->stats->oldest_wait_days( true ) ),
				'action' => __( 'Start reviewing', 'vakanssi' ),
				'href'   => $this->list_url(),
				'tone'   => $this->age_tone( $this->stats->oldest_wait_days( true ), $unviewed ),
			)
		);

		// @todo Per-job pipelines: reads the global template pipeline (job_id = 0).
		$offer_stage = $this->stages->offer_stage_id( 0 );
		$split       = $offer_stage > 0 ? $this->stats->stage_split( $offer_stage ) : array(
			'counted'  => 0,
			'left_out' => 0,
		);
		$offers      = $split['counted'];
		$offer_age   = $offer_stage > 0 ? $this->stats->oldest_in_stage( $offer_stage ) : null;
		// The list behind "Review offers" shows every application in the stage,
		// anonymised and no-longer-active ones too (they must stay findable), so say how
		// many of those the count leaves out.
		$offer_extra = $split['left_out'];
		$this->queue_tile(
			array(
				'label'  => __( 'Offers out', 'vakanssi' ),
				'value'  => $offers,
				'sub'    => $offers > 0 ? $this->waiting_line( $offer_age ) : __( 'none awaiting a decision', 'vakanssi' ),
				'action' => __( 'Review offers', 'vakanssi' ),
				'href'   => $this->list_url( 0, $offer_stage ),
				'tone'   => $this->age_tone( $offer_age, $offers ),
				'note'   => $offer_extra > 0
					? sprintf(
						/* translators: %d: number of applications in the stage that the count leaves out. */
						__( 'The list also shows %d more that are anonymised or no longer active', 'vakanssi' ),
						$offer_extra
					)
					: '',
			)
		);

		if ( $this->modules && $this->modules->is_active( 'interviews' ) ) {
			$start = get_gmt_from_date( current_time( 'Y-m-d' ) . ' 00:00:00' );
			$end   = get_gmt_from_date( gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' +7 days' ) ) . ' 23:59:59' );
			$week  = ( new InterviewRepository() )->count_between( $start, $end );
			$this->queue_tile(
				array(
					'label'  => __( 'Interviews next 7 days', 'vakanssi' ),
					'value'  => $week,
					'sub'    => $week > 0 ? __( 'scheduled with candidates', 'vakanssi' ) : __( 'nothing booked yet', 'vakanssi' ),
					'action' => __( 'See what is booked', 'vakanssi' ),
					'href'   => '#vakanssi-interviews',
					'tone'   => '',
				)
			);
		} else {
			$this->queue_tile(
				array(
					'label'  => __( 'In the pipeline', 'vakanssi' ),
					'value'  => $active,
					'sub'    => __( 'active applications', 'vakanssi' ),
					'action' => __( 'Open the board', 'vakanssi' ),
					'href'   => $this->list_url(),
					'tone'   => '',
				)
			);
		}

		// Count the roles a candidate can actually apply to, not every published
		// post (docs audit #20): an expired, password-protected or sample role
		// used to count as open, and the line under it said "all receiving
		// applications" on a site with no jobs at all. Roles with no applicants
		// still count, because the tile exists to surface them.
		$roles     = $this->open_roles();
		$routes    = $roles['routes'];
		$open_jobs = count( $routes );
		$quiet     = 0;
		foreach ( $this->stats->jobs_without_applications( self::QUIET_JOB_DAYS ) as $row ) {
			// Only a role taking applications through this plugin's own form can
			// be quiet: a closed role is not a distribution problem, and the
			// applicants of a role that applies on another site never reach
			// this plugin, so "no applicants yet" would be a guess.
			if ( isset( $routes[ (int) $row['job_id'] ] ) && 'form' === $routes[ (int) $row['job_id'] ] ) {
				++$quiet;
			}
		}

		if ( $quiet > 0 ) {
			$open_sub = sprintf(
				/* translators: %d: number of published roles with no applications yet. */
				_n( '%d with no applicants yet', '%d with no applicants yet', $quiet, 'vakanssi' ),
				$quiet
			);
		} elseif ( $open_jobs > 0 ) {
			$open_sub = __( 'taking applications', 'vakanssi' );
		} elseif ( $roles['published'] > 0 ) {
			$open_sub = __( 'none taking applications', 'vakanssi' );
		} else {
			$open_sub = __( 'no jobs published yet', 'vakanssi' );
		}

		// The jobs list registers `edit_posts => vakanssi_manage_jobs` (see
		// JobPostType), and a Hiring Manager holds no MANAGE_JOBS (see
		// Capabilities::role_map()), so for that role "See roles" was a
		// wp_die() dressed as a call to action, on a screen HiringWorkspace
		// deliberately lands them on. Admin::getting_started_items() already
		// settled the standard: an item nobody can act on is not an entry, it
		// is a dead end. The count is still worth reading, so only the link
		// goes. It is not re-pointed at the inbox because two tiles in this
		// same row already land there, and a "See roles" that quietly opened
		// the applications list would be the same broken promise pointing a
		// different way.
		$can_manage_jobs = current_user_can( \Vakanssi\Security\Capabilities::MANAGE_JOBS );
		$this->queue_tile(
			array(
				'label'  => __( 'Open roles', 'vakanssi' ),
				'value'  => $open_jobs,
				'sub'    => $open_sub,
				'action' => __( 'See roles', 'vakanssi' ),
				'href'   => $can_manage_jobs ? admin_url( 'edit.php?post_type=vakanssi_job' ) : '',
				'tone'   => $quiet > 0 ? 'warn' : '',
			)
		);

		echo '</div>';
	}

	/**
	 * The published roles a member of the public can apply to, and how.
	 *
	 * One query for every published role (and one to prime their meta), then
	 * the intake gate's own answer per role
	 * ({@see \Vakanssi\Modules\Intake\CaptureService::public_apply_route()}),
	 * so this count and the apply endpoint read the same rules. No row cap: a
	 * ceiling on a "how many" query is a ceiling on the answer.
	 *
	 * Whole posts, not `'fields' => 'ids'`: the gate reads each role through
	 * get_post(), so the rows have to be loaded either way, and an ids query
	 * followed by _prime_post_caches() is one query more for the same rows
	 * (HiringHqRenderBudgetTest measured 20 against 19).
	 *
	 * @return array{published: int, routes: array<int, string>} Published role
	 *         count, and `form` or `external` keyed by the id of each open role.
	 */
	private function open_roles() {
		$jobs = get_posts(
			array(
				'post_type'              => 'vakanssi_job',
				'post_status'            => 'publish',
				'posts_per_page'         => -1,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			)
		);

		$routes = array();
		foreach ( $jobs as $job ) {
			$route = CaptureService::public_apply_route( $job->ID );
			if ( '' !== $route ) {
				$routes[ (int) $job->ID ] = $route;
			}
		}

		return array(
			'published' => count( $jobs ),
			'routes'    => $routes,
		);
	}

	/**
	 * "oldest waiting N days", or a quiet line when the queue is empty.
	 *
	 * @param int|null $days Age of the longest wait.
	 * @return string
	 */
	private function waiting_line( $days ) {
		if ( null === $days ) {
			return __( 'nothing waiting', 'vakanssi' );
		}

		if ( 0 === $days ) {
			return __( 'all arrived today', 'vakanssi' );
		}

		return sprintf(
			/* translators: %d: number of days the longest-waiting candidate has waited. */
			_n( 'oldest waiting %d day', 'oldest waiting %d days', $days, 'vakanssi' ),
			$days
		);
	}

	/**
	 * Tone for a queue, from how long its oldest item has waited.
	 *
	 * Colour follows the wait, not the size of the number: a stack of applications
	 * that all arrived this morning is a normal day's work, and painting it red
	 * teaches people to ignore red.
	 *
	 * @param int|null $days  Age of the longest wait.
	 * @param int      $count Items in the queue.
	 * @return string '' | 'warn' | 'late'.
	 */
	private function age_tone( $days, $count ) {
		if ( (int) $count < 1 || null === $days ) {
			return '';
		}
		if ( $days >= self::LATE_DAYS ) {
			return 'late';
		}
		if ( $days >= self::AGING_DAYS ) {
			return 'warn';
		}

		return '';
	}

	/**
	 * One queue tile: a number, what it is, how long it has waited, and the link
	 * that clears it.
	 *
	 * An empty `href` renders the tile as a plain `<div>` instead: some readers
	 * are entitled to the number but hold no capability for the screen behind
	 * it, and a link that ends in `wp_die()` is worse than no link at all.
	 *
	 * @param array<string, mixed> $args Tile arguments.
	 * @return void
	 */
	private function queue_tile( array $args ) {
		$href  = isset( $args['href'] ) ? (string) $args['href'] : '';
		$stats = sprintf(
			'<span class="vakanssi-queue__label">%1$s</span><span class="vakanssi-queue__value">%2$s</span><span class="vakanssi-queue__sub">%3$s</span>',
			esc_html( (string) $args['label'] ),
			esc_html( number_format_i18n( (int) $args['value'] ) ),
			esc_html( (string) $args['sub'] )
		);
		if ( ! empty( $args['note'] ) ) {
			$stats .= '<span class="vakanssi-queue__sub vakanssi-queue__note">' . esc_html( (string) $args['note'] ) . '</span>';
		}

		if ( '' === $href ) {
			printf(
				'<div class="vakanssi-queue is-static%1$s">%2$s</div>',
				'' !== $args['tone'] ? ' is-' . esc_attr( (string) $args['tone'] ) : '',
				wp_kses_post( $stats )
			);

			return;
		}

		printf(
			'<a class="vakanssi-queue%1$s" href="%2$s">%3$s<span class="vakanssi-queue__go">%4$s</span></a>',
			'' !== $args['tone'] ? ' is-' . esc_attr( (string) $args['tone'] ) : '',
			esc_url( $href ),
			wp_kses_post( $stats ),
			esc_html( (string) $args['action'] )
		);
	}

	/**
	 * Pipeline funnel: stage bars with the biggest open pile-up highlighted.
	 *
	 * @return void
	 */
	private function render_funnel() {
		$bars = DashboardFunnel::bars( $this->stats->stage_distribution() );

		$this->hq_card_open(
			'chart',
			__( 'Pipeline', 'vakanssi' ),
			__( 'Candidates by current stage', 'vakanssi' ),
			array(
				array(
					'type' => 'chip',
					'text' => __( 'All time', 'vakanssi' ),
				),
			)
		);

		$total = 0;
		foreach ( $bars as $bar ) {
			$total += (int) $bar['count'];
		}

		if ( empty( $bars ) ) {
			// Two different situations, told apart. The bars are the stage
			// template mapped onto live counts, so an empty template leaves
			// nothing to add up and a site with a full board was told it had
			// no applications.
			// That is the more damaging of the two, so it gets its own sentence
			// and the switch that fixes it.
			printf(
				'<p class="vakanssi-dash-empty">%1$s %2$s</p>',
				esc_html__( 'Your pipeline has no stages yet, so there is nothing to chart.', 'vakanssi' ),
				wp_kses_post( $this->pipeline_settings_link_html() )
			);
		} elseif ( 0 === $total ) {
			echo '<p class="vakanssi-dash-empty">' . esc_html__( 'No applications yet.', 'vakanssi' ) . '</p>';
		} else {
			echo '<ul class="vakanssi-funnel">';
			foreach ( $bars as $bar ) {
				$pileup = ! empty( $bar['pileup'] );
				printf( '<li class="vakanssi-funnel-row%s">', $pileup ? ' is-pileup' : '' );

				// Stage name, with a non-colour bottleneck signal (warning glyph
				// + screen-reader label) so the pile-up is not conveyed by the
				// red tint alone.
				echo '<span class="vakanssi-funnel-name"';
				if ( $pileup ) {
					// A tab stop, unlike the Settings twin this bubble copies
					// ({@see \Vakanssi\Modules\Pipeline\StagesSettingsPage::render_row()}):
					// there the padlock's reason is also printed in the count
					// beside it and in the note under the table, so hovering was
					// a shortcut. Here the row says "Most waiting" and nothing
					// else on the screen says what that means, so with no tab
					// stop a keyboard user who is not running a screen reader
					// could never reach the sentence at all.
					echo ' tabindex="0"';
				}
				echo '>';
				if ( $pileup ) {
					echo '<span class="vakanssi-funnel-flag">' . wp_kses( SettingsUi::icon( 'info' ), Svg::icons() ) . '</span>';
					echo '<span class="screen-reader-text">' . esc_html__( 'Bottleneck: ', 'vakanssi' ) . '</span>';
				}
				// The stage name is wrapped rather than left as a bare text node so
				// it is the part that truncates. `text-overflow` does nothing on a
				// flex container, so hiding the overflow on the cell itself hard-cut
				// whichever item happened to sit past the edge, and that item was the
				// badge below: the one signal on this row that does not depend on
				// seeing the colour.
				printf( '<span class="vakanssi-funnel-label">%s</span>', esc_html( $bar['name'] ) );
				if ( $pileup ) {
					// Colour alone said "alarm" with nothing to explain it, and this
					// stage holding the most people is normal working state, not a
					// fault. The words carry the meaning; the tint only draws the eye.
					echo '<span class="vakanssi-funnel-tag">' . esc_html__( 'Most waiting', 'vakanssi' ) . '</span>';

					// What "Most waiting" means, in a CSS bubble rather than a
					// `title` attribute: a browser sits on a title for about a
					// second, cannot be styled to match the screen, and shows
					// nothing at all on a touch device. Same pattern as the
					// padlock on Settings, Pipeline.
					//
					// Two copies of the one sentence, one per audience. A single
					// shared node is either hidden from assistive tech along with
					// the bubble or announced twice when the bubble is exposed;
					// the bubble is aria-hidden and the screen-reader twin beside
					// it carries the text.
					$why = __( 'Bottleneck: the stage holding the most active candidates', 'vakanssi' );
					printf(
						'<span class="vakanssi-funnel-why" aria-hidden="true">%1$s</span><span class="screen-reader-text">%2$s</span>',
						esc_html( $why ),
						esc_html( $why )
					);
				}
				echo '</span>';

				printf(
					'<span class="vakanssi-funnel-track"><span class="vakanssi-funnel-bar" style="width:%1$d%%;"></span></span>',
					(int) $bar['width']
				);
				printf( '<span class="vakanssi-funnel-count">%s</span>', esc_html( number_format_i18n( (int) $bar['count'] ) ) );
				echo '</li>';
			}
			echo '</ul>';
		}

		$this->hq_card_close();
	}

	/**
	 * The "here is where stages live" half of an empty-pipeline explanation: a
	 * link to Settings, Pipeline for whoever may edit stages, and who to ask for
	 * everyone else. Modelled on {@see Admin::features_link_html()}, for the same
	 * reason: an operator who cannot act on the sentence is better served by
	 * being told who can than by a link that ends in a permission error.
	 *
	 * Both capabilities, not just MANAGE_PIPELINE: the stages editor is gated on
	 * that one ({@see \Vakanssi\Modules\Pipeline\StagesSettingsPage}), but it
	 * lives inside a Settings tab, and reaching Settings at all needs
	 * MANAGE_SETTINGS. Testing only the inner cap would hand a role holding one
	 * without the other the same dead link this screen has just finished
	 * removing from its "Open roles" tile. `InboxPage` already links to this
	 * exact screen and already checks both; this matches it rather than
	 * inventing a second answer.
	 *
	 * @return string Escaped markup.
	 */
	private function pipeline_settings_link_html() {
		$may_edit = current_user_can( \Vakanssi\Security\Capabilities::MANAGE_PIPELINE )
			&& current_user_can( \Vakanssi\Security\Capabilities::MANAGE_SETTINGS );

		if ( ! $may_edit ) {
			return esc_html__( 'Ask an administrator to set up the pipeline.', 'vakanssi' );
		}

		return sprintf(
			'<a href="%s">%s</a>',
			esc_url(
				add_query_arg(
					array(
						'page' => Admin::MENU_SLUG . '-settings',
						'tab'  => 'pipeline',
					),
					admin_url( 'admin.php' )
				)
			),
			esc_html__( 'Add stages under Settings, Pipeline.', 'vakanssi' )
		);
	}

	/**
	 * Per-job snapshot: open-count bars + unviewed badge + oldest-applicant age.
	 * The top {@see PER_JOB_VISIBLE} jobs show by default; any remainder collapses
	 * behind a "Show all (N)" / "Show fewer" toggle — a real <details> element, so
	 * it works without JS and stays keyboard-accessible — keeping a long roster
	 * from dominating the footer.
	 *
	 * @param array<int, array<string, mixed>> $per_job Rows from PipelineStats::per_job_detail().
	 * @return void
	 */
	private function render_per_job( array $per_job ) {
		$this->hq_card_open( 'briefcase', __( 'Open applications by job', 'vakanssi' ) );

		if ( empty( $per_job ) ) {
			echo '<p class="vakanssi-dash-empty">' . esc_html__( 'No open applications yet.', 'vakanssi' ) . '</p>';
			$this->hq_card_close();
			return;
		}

		$max = 0;
		foreach ( $per_job as $row ) {
			if ( $row['count'] > $max ) {
				$max = $row['count'];
			}
		}

		$total   = count( $per_job );
		$visible = array_slice( $per_job, 0, self::PER_JOB_VISIBLE );
		$hidden  = array_slice( $per_job, self::PER_JOB_VISIBLE );

		echo '<ul class="vakanssi-joblist">';
		foreach ( $visible as $row ) {
			$this->job_row( $row, $max );
		}
		echo '</ul>';

		if ( ! empty( $hidden ) ) {
			echo '<details class="vakanssi-more">';
			printf(
				'<summary class="vakanssi-more-toggle"><span class="vakanssi-more-show">%s</span><span class="vakanssi-more-hide">%s</span></summary>',
				esc_html( sprintf( /* translators: %d: total number of jobs. */ __( 'Show all (%d)', 'vakanssi' ), $total ) ),
				esc_html__( 'Show fewer', 'vakanssi' )
			);
			echo '<ul class="vakanssi-joblist">';
			foreach ( $hidden as $row ) {
				$this->job_row( $row, $max );
			}
			echo '</ul></details>';
		}

		$this->hq_card_close();
	}

	/**
	 * One per-job row (a link) for the "Open applications by job" list.
	 *
	 * @param array<string, mixed> $row One row from PipelineStats::per_job_detail().
	 * @param int                  $max Busiest job's open count (bar scaling reference).
	 * @return void
	 */
	private function job_row( array $row, $max ) {
		$width = $max > 0 ? (int) round( $row['count'] / $max * 100 ) : 0;
		echo '<li>';
		printf(
			'<a class="vakanssi-jobrow" href="%s">',
			esc_url( $this->list_url( (int) $row['job_id'] ) )
		);
		printf(
			'<span class="vakanssi-jobrow-title">%s</span>',
			esc_html( JobTitle::for_job( $row['job_title'], $row['job_id'] ) )
		);
		echo '<span class="vakanssi-jobrow-meta">';
		if ( $row['unviewed'] > 0 ) {
			// "3 new" says how many; the word that says new WHAT was a `title`,
			// which meant a mouse was the only way to it. It is a label, not an
			// explanation, so it does not want a hover bubble: the badge simply
			// finishes its own sentence for anyone listening, and the "Unviewed"
			// queue at the top of the screen already gives sighted readers the
			// same word.
			printf(
				'<span class="vakanssi-jobrow-badge">%1$s<span class="screen-reader-text"> %2$s</span></span>',
				esc_html( sprintf( /* translators: %d: unviewed count. */ __( '%d new', 'vakanssi' ), (int) $row['unviewed'] ) ),
				esc_html__( 'unviewed', 'vakanssi' )
			);
		}
		if ( $row['oldest_days'] > 0 ) {
			printf(
				'<span class="vakanssi-jobrow-age">%s</span>',
				// The unit is a word, not a "d" glued to the number: an abbreviation
				// no translation could pluralise left an English letter on Hebrew sites.
				esc_html( sprintf( /* translators: %s: number of days the oldest applicant has waited. */ _n( 'oldest %s day', 'oldest %s days', (int) $row['oldest_days'], 'vakanssi' ), number_format_i18n( (int) $row['oldest_days'] ) ) )
			);
		}
		echo '</span>';
		printf( '<span class="vakanssi-jobrow-track"><span class="vakanssi-jobrow-bar" style="width:%d%%;"></span></span>', (int) $width );
		printf( '<span class="vakanssi-jobrow-count">%s</span>', esc_html( number_format_i18n( (int) $row['count'] ) ) );
		echo '</a></li>';
	}

	/**
	 * Recent-activity feed: the latest applications, from
	 * `ApplicationRepository::recent()`, whatever has become of them since. One
	 * that reached an outcome says which after its job ("Engineer · Hired"), so
	 * a hire is not mistaken for a new arrival waiting on someone. The names
	 * are {@see ApplicationShape::status_label()}'s, the drawer's own.
	 *
	 * @return void
	 */
	private function render_activity() {
		$recent = ( new ApplicationRepository() )->recent( 6 );

		$this->hq_card_open( 'file', __( 'Latest applications', 'vakanssi' ) );

		if ( empty( $recent ) ) {
			echo '<p class="vakanssi-dash-empty">' . esc_html__( 'No applications yet.', 'vakanssi' ) . '</p>';
			$this->hq_card_close();
			return;
		}

		$now = time();
		echo '<ul class="vakanssi-activity">';
		foreach ( $recent as $row ) {
			$name = '' !== $row['candidate_name'] ? $row['candidate_name'] : __( '(no name)', 'vakanssi' );
			$ts   = strtotime( $row['created_at'] . ' UTC' );
			$ago  = $ts ? sprintf( /* translators: %s: human time difference, e.g. "2 hours". */ __( '%s ago', 'vakanssi' ), human_time_diff( $ts, $now ) ) : '';
			$meta = JobTitle::for_job( $row['job_title'], $row['job_id'] );
			// Every status but `active` (still in the pipeline) is something
			// that happened to the application, named as the drawer and the
			// printed sheet name it.
			$status = strtolower( trim( (string) $row['status'] ) );
			if ( '' !== $status && 'active' !== $status ) {
				$meta .= ' · ' . ApplicationShape::status_label( (string) $row['status'] );
			}
			printf(
				'<li><a class="vakanssi-activity-row" href="%s"><span class="vakanssi-activity-name">%s</span><span class="vakanssi-activity-meta">%s</span><span class="vakanssi-activity-time">%s</span></a></li>',
				esc_url( $this->open_url( (int) $row['id'] ) ),
				esc_html( $name ),
				esc_html( $meta ),
				esc_html( $ago )
			);
		}
		echo '</ul>';

		$this->hq_card_close();
	}

	/**
	 * Upcoming interviews widget (Interviews module active), or a card saying
	 * the feature is switched off.
	 *
	 * @return void
	 */
	private function render_interviews() {
		if ( ! ( $this->modules && $this->modules->is_active( 'interviews' ) ) ) {
			$this->module_off_card( 'calendar', __( 'Upcoming interviews', 'vakanssi' ), 'interviews' );
			return;
		}

		$interviews = ( new InterviewRepository() )->upcoming( gmdate( 'Y-m-d H:i:s' ), 5 );

		// The "Interviews next 7 days" tile links here. tabindex="-1" because a
		// fragment target that cannot hold focus is scrolled to and nothing more,
		// so the keyboard stays where it was, at the top of the document.
		echo '<span id="vakanssi-interviews" class="vakanssi-anchor" tabindex="-1"></span>';
		$this->hq_card_open( 'calendar', __( 'Upcoming interviews', 'vakanssi' ) );

		if ( empty( $interviews ) ) {
			echo '<p class="vakanssi-dash-empty">' . esc_html__( 'No interviews scheduled.', 'vakanssi' ) . '</p>';
			$this->hq_card_close();
			return;
		}

		echo '<ul class="vakanssi-activity">';
		foreach ( $interviews as $interview ) {
			$ts   = isset( $interview['scheduled_at'] ) ? strtotime( (string) $interview['scheduled_at'] . ' UTC' ) : 0;
			$when = $ts ? wp_date( vakanssi_datetime_format(), $ts ) : '';
			$name = isset( $interview['candidate_name'] ) ? (string) $interview['candidate_name'] : '';
			// An interview with no title of its own is stored as ''.
			$title = trim( (string) $interview['title'] );
			$title = '' !== $title ? $title : __( 'Interview', 'vakanssi' );
			printf(
				'<li><a class="vakanssi-activity-row" href="%s"><span class="vakanssi-activity-name">%s</span><span class="vakanssi-activity-meta">%s</span><span class="vakanssi-activity-time">%s</span></a></li>',
				esc_url( $this->open_url( (int) $interview['application_id'] ) ),
				esc_html( $title ),
				esc_html( $name ),
				esc_html( $when )
			);
		}
		echo '</ul>';

		$this->hq_card_close();
	}

	/**
	 * A card standing in for a slot whose module is switched off.
	 *
	 * It says the feature is switched off and links a settings manager to the
	 * switch under Tools, Features; anyone else is told to ask an
	 * administrator. The copy and the capability split are
	 * {@see \Vakanssi\Admin\Admin::render_unavailable_module_notice()}'s, so a
	 * switched-off feature explains itself the same way wherever it is met.
	 *
	 * @param string $icon  Icon key (see SettingsUi::icon()).
	 * @param string $title Card title.
	 * @param string $id    Module id.
	 * @return void
	 */
	private function module_off_card( $icon, $title, $id ) {
		$module = $this->modules ? $this->modules->get( $id ) : null;
		if ( null === $module ) {
			return;
		}

		$this->hq_card_open( $icon, $title );
		printf(
			'<p class="vakanssi-dash-empty">%1$s %2$s</p>',
			esc_html(
				sprintf(
					// Kept identical to the twin in
					// Admin::render_pipeline_off_card(): one msgid emitted from
					// two places reaches the translator as a single entry
					// carrying both notes.
					/* translators: %s: Feature name, as shown under Tools, Features. */
					__( '%s is switched off, so there is nothing to show here.', 'vakanssi' ),
					$module->label()
				)
			),
			wp_kses_post( Admin::features_link_html() )
		);
		$this->hq_card_close();
	}

	/**
	 * Inbox list URL, optionally filtered by job.
	 *
	 * @param int $job_id Job id (0 = all).
	 * @return string
	 */
	private function list_url( $job_id = 0, $stage_id = 0 ) {
		$args = array(
			'page' => InboxPage::SLUG,
			'view' => 'list',
		);
		if ( $job_id > 0 ) {
			$args['job'] = $job_id;
		}
		// The inbox reads `stage` (InboxPage::filter_bar), so a queue that
		// describes one stage can hand over the filtered slice it names instead
		// of dropping the operator into the whole list.
		if ( $stage_id > 0 ) {
			$args['stage'] = $stage_id;
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Board URL that auto-opens a candidate drawer.
	 *
	 * @param int $application_id Application id.
	 * @return string
	 */
	private function open_url( $application_id ) {
		return add_query_arg(
			array(
				'page' => InboxPage::SLUG,
				'view' => 'board',
				'open' => $application_id,
			),
			admin_url( 'admin.php' )
		);
	}
}
