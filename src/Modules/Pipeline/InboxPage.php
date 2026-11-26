<?php
/**
 * Candidate inbox admin page.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Admin\Admin;
use Vakanssi\Core\DesignTokens;
use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Modules\Email\EmailTemplates;
use Vakanssi\Security\AuthorizationPolicy;
use Vakanssi\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The "Applications" screen under the Hiring menu: a filterable, searchable inbox
 * with bulk stage moves and deletes. Visible to anyone who can view applications
 * (recruiters, hiring managers, HR), not just administrators.
 */
class InboxPage {

	/**
	 * Admin page slug. Historically named `vakanssi-candidates` (this screen was
	 * once "Candidates"); the label is now "Applications" while the person-centric
	 * CRM took the "Candidates" label. The slug is frozen — it is baked into
	 * already-sent notification/interview email deep-links — so treat this constant
	 * as the single source of truth rather than hard-coding the string.
	 */
	const SLUG = 'vakanssi-candidates';

	/**
	 * Nonce action guarding the stored view/grouping preference.
	 *
	 * The screen still honours ?view= and ?group= for the current render without
	 * one, because those are ordinary navigation. Only WRITING the preference to
	 * user meta needs the nonce, so a crafted link cannot silently reconfigure a
	 * recruiter's screen for every future visit.
	 */
	const VIEW_PREF_ACTION = 'vakanssi_candidates_view_pref';

	/**
	 * @var StageService
	 */
	private $stages;

	/**
	 * @var PipelineService
	 */
	private $pipeline;

	/**
	 * @var ApplicationService
	 */
	private $applications;

	/**
	 * @var AuthorizationPolicy
	 */
	private $authz;

	/**
	 * Constructor.
	 *
	 * @param StageService        $stages       Stage service.
	 * @param PipelineService     $pipeline     Pipeline move service.
	 * @param ApplicationService  $applications Application lifecycle service.
	 * @param AuthorizationPolicy $authz        Authorization policy.
	 */
	public function __construct( StageService $stages, PipelineService $pipeline, ApplicationService $applications, AuthorizationPolicy $authz ) {
		$this->stages       = $stages;
		$this->pipeline     = $pipeline;
		$this->applications = $applications;
		$this->authz        = $authz;
	}

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 11 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Add the Candidates submenu under the Hiring menu.
	 *
	 * @return void
	 */
	public function register_menu() {
		$hook = add_submenu_page(
			Admin::MENU_SLUG,
			__( 'Applications', 'vakanssi' ),
			__( 'Applications', 'vakanssi' ),
			Capabilities::VIEW_APPLICATIONS,
			self::SLUG,
			array( $this, 'render' )
		);

		// Process bulk actions on the page's load hook — BEFORE any HTML is sent —
		// so the post-action wp_safe_redirect() actually works. Running this inside
		// render() (after headers) is why a bulk move showed a blank screen.
		if ( $hook ) {
			add_action( 'load-' . $hook, array( $this, 'handle_load' ) );
		}
	}

	/**
	 * Resolve the active Candidates view: explicit ?view= param, else the user's
	 * saved preference, else Board.
	 *
	 * @return string 'board' or 'list'.
	 */
	public static function current_view() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view switch.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		if ( 'list' === $view || 'board' === $view ) {
			return $view;
		}
		$saved = get_user_meta( get_current_user_id(), 'vakanssi_candidates_view', true );
		return 'list' === $saved ? 'list' : 'board';
	}

	/**
	 * Resolve the active List grouping: explicit ?group= param, else the user's
	 * saved preference, else flat (one row per application).
	 *
	 * @return string 'person' (group by person) or '' (flat).
	 */
	public static function current_group() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only grouping toggle.
		$group = isset( $_GET['group'] ) ? sanitize_key( wp_unslash( $_GET['group'] ) ) : null;
		if ( null !== $group ) {
			return 'person' === $group ? 'person' : '';
		}
		return 'person' === get_user_meta( get_current_user_id(), 'vakanssi_candidates_group', true ) ? 'person' : '';
	}

	/**
	 * Run a pending bulk action early (on the Candidates page load), and record
	 * an explicit view/grouping choice.
	 *
	 * @return void
	 */
	public function handle_load() {
		if ( ! current_user_can( Capabilities::VIEW_APPLICATIONS ) ) {
			return;
		}

		// Suppress WordPress's native "Screen Options" panel on this screen.
		// Building the list table below (for bulk-action detection) side-effect-
		// registers its columns, which makes core show a column-toggle panel — but
		// only here, not on the Candidates screen, and it means nothing on the
		// default Board view. Vakanssi uses its own view controls, so hide it for
		// a consistent, uncluttered UI across the people screens.
		add_filter( 'screen_options_show_screen', '__return_false' );
		// Remember an explicit view/grouping choice for next time.
		//
		// These WRITE user meta, so they are gated on a nonce even though the
		// values are allowlisted to four literals: a state-changing GET is the
		// shape that gets flagged, and without the gate a crafted link could
		// reconfigure a recruiter's screen for every future visit. Reading
		// ?view= / ?group= for the CURRENT render is unaffected and still
		// nonce-free, because that is ordinary navigation.
		$pref_nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( '' !== $pref_nonce && wp_verify_nonce( $pref_nonce, self::VIEW_PREF_ACTION ) ) {
			if ( isset( $_GET['view'] ) ) {
				$chosen = sanitize_key( wp_unslash( $_GET['view'] ) );
				if ( 'board' === $chosen || 'list' === $chosen ) {
					update_user_meta( get_current_user_id(), 'vakanssi_candidates_view', $chosen );
				}
			}
			if ( isset( $_GET['group'] ) ) {
				$group = 'person' === sanitize_key( wp_unslash( $_GET['group'] ) ) ? 'person' : '';
				update_user_meta( get_current_user_id(), 'vakanssi_candidates_group', $group );
			}
		}
		$action = ( new CandidatesListTable( $this->stages ) )->current_action();
		if ( $action ) {
			$this->handle_bulk( $action );
		}
	}

	/**
	 * Enqueue inbox styles on the Candidates screen.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue( $hook ) {
		if ( false === strpos( (string) $hook, self::SLUG ) ) {
			return;
		}
		if ( file_exists( VAKANSSI_PLUGIN_DIR . 'assets/css/admin.css' ) ) {
			wp_enqueue_style( 'vakanssi-admin', VAKANSSI_PLUGIN_URL . 'assets/css/admin.css', array( DesignTokens::HANDLE ), VAKANSSI_VERSION );
		}
		$js = VAKANSSI_PLUGIN_DIR . 'assets/js/candidates.js';
		wp_enqueue_script( 'vakanssi-candidates', VAKANSSI_PLUGIN_URL . 'assets/js/candidates.js', array(), file_exists( $js ) ? (string) filemtime( $js ) : VAKANSSI_VERSION, true );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only job filter, mirrors CandidatesListTable::current_job().
		$job    = isset( $_GET['job'] ) ? absint( wp_unslash( $_GET['job'] ) ) : 0;
		$stages = $this->stages->for_job( $job );

		// Announce EVERY won/lost bulk move — it's a candidate-facing outcome — and
		// flag whether an email will actually go out. A won move with the offer
		// email off (the shipped default) used to run silently; now the confirm
		// says plainly that no one will be emailed.
		$email_stages = array();
		$templates    = new EmailTemplates();
		foreach ( $stages as $stage ) {
			if ( 'lost' === $stage['type'] || 'won' === $stage['type'] ) {
				$template = 'lost' === $stage['type'] ? 'reject' : 'offer';

				$email_stages[ (string) $stage['id'] ] = array(
					'type'   => $stage['type'],
					'name'   => $stage['name'],
					'emails' => $templates->is_enabled( $template ),
				);

				continue;
			}

			/**
			 * Whether entering this stage emails the candidate by itself.
			 *
			 * An open move sends no email by itself, so nothing announced it.
			 * A module that emails on stage entry makes it candidate-facing, and
			 * a bulk move of fifty into such a stage mailed all fifty with no
			 * prompt. This screen cannot know which stages do that, so the module
			 * answers here.
			 *
			 * Only true stages are added: an ordinary open move must not start
			 * asking for confirmation it has never needed.
			 *
			 * @since 0.33.40
			 *
			 * @param bool $emails   Whether entering this stage emails the candidate.
			 * @param int  $stage_id Stage id.
			 */
			if ( ! apply_filters( 'vakanssi/pipeline/stage_emails_on_entry', false, (int) $stage['id'] ) ) {
				continue;
			}

			$email_stages[ (string) $stage['id'] ] = array(
				'type'   => 'open',
				'name'   => $stage['name'],
				'emails' => true,
			);
		}

		wp_localize_script(
			'vakanssi-candidates',
			'vakanssiCandidates',
			array(
				/* translators: %d: number of applications. */
				'confirmDelete'         => __( 'Permanently delete %d selected application(s)? This also removes their CVs and history and cannot be undone.', 'vakanssi' ),
				'emailStages'           => $email_stages,
				/* translators: 1: number of applications, 2: stage name. */
				'confirmMoveLost'       => __( 'Move %1$d selected application(s) to “%2$s”? Each candidate will receive the rejection email.', 'vakanssi' ),
				/* translators: 1: number of applications, 2: stage name. */
				'confirmMoveWon'        => __( 'Move %1$d selected application(s) to “%2$s”? Each candidate will receive the offer email.', 'vakanssi' ),
				/* translators: 1: number of applications, 2: stage name. */
				'confirmMoveLostSilent' => __( 'Move %1$d selected application(s) to “%2$s”? No email will be sent; the rejection email is off (Settings → Emails).', 'vakanssi' ),
				/* translators: 1: number of applications, 2: stage name. */
				'confirmMoveWonSilent'  => __( 'Move %1$d selected application(s) to “%2$s”? No email will be sent; the offer email is off (Settings → Emails).', 'vakanssi' ),
				/* translators: 1: number of applications, 2: stage name. */
				'confirmMoveOpen'       => __( 'Move %1$d selected application(s) to “%2$s”? Each candidate will receive that stage\'s automated email.', 'vakanssi' ),
			)
		);
	}

	/**
	 * Render the merged Applications screen: a Pipeline/List toggle, then either
	 * the Kanban mount point (board) or the list table (list). The 'board' view
	 * key is kept internally (URL param + saved pref); only its label reads
	 * "Pipeline".
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( Capabilities::VIEW_APPLICATIONS ) ) {
			wp_die( esc_html__( 'You do not have permission to view candidates.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		// Add-application mode: the "Add application" title button switches this
		// screen into the add form (like "Add candidate" on the Candidates
		// screen), rather than a separate menu item. The form is nonce-protected
		// on submit; this is a read-only mode switch.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only mode switch: the flag only picks the Add application form, whose submit verifies its own nonce in AddApplicationPage::handle().
		if ( isset( $_GET['vakanssi_add'] ) && current_user_can( Capabilities::EDIT_APPLICATION ) ) {
			echo '<div class="wrap vakanssi-wrap">';
			( new AddApplicationPage() )->render_body();
			echo '</div>';
			return;
		}

		$view    = self::current_view();
		$add_url = current_user_can( Capabilities::EDIT_APPLICATION )
			? add_query_arg(
				array(
					'page'         => self::SLUG,
					'vakanssi_add' => 1,
				),
				admin_url( 'admin.php' )
			)
			: '';
		?>
		<div class="wrap vakanssi-wrap">
			<div class="vakanssi-apphead">
				<h1 class="wp-heading-inline"><?php esc_html_e( 'Applications', 'vakanssi' ); ?></h1>
				<?php if ( '' !== $add_url ) : ?>
					<a href="<?php echo esc_url( $add_url ); ?>" class="page-title-action"><?php esc_html_e( 'Add application', 'vakanssi' ); ?></a>
				<?php endif; ?>
				<?php
				// The columns are configured two screens away, which is where
				// "what is this board and can I change it" goes unanswered.
				// Contextual, and only for whoever may actually edit them.
				if ( current_user_can( Capabilities::MANAGE_PIPELINE ) && current_user_can( Capabilities::MANAGE_SETTINGS ) ) :
					$stages_url = add_query_arg(
						array(
							'page' => 'vakanssi-settings',
							'tab'  => 'pipeline',
						),
						admin_url( 'admin.php' )
					);
					?>
					<a href="<?php echo esc_url( $stages_url ); ?>" class="page-title-action"><?php esc_html_e( 'Customize stages', 'vakanssi' ); ?></a>
				<?php endif; ?>
				<?php $this->view_switch( $view ); ?>
			</div>
			<p class="vakanssi-view-hint"><?php esc_html_e( 'Pipeline view is a drag-and-drop board; List view adds sorting, filtering, and bulk actions.', 'vakanssi' ); ?></p>
			<?php // Marker below the hint: core hoists every notice to just after it. ?>
			<hr class="wp-header-end" />
			<?php $this->result_notice(); ?>
			<?php if ( 'board' === $view ) : ?>
				<div id="vakanssi-pipeline-root"></div>
				<noscript><p><?php esc_html_e( 'The pipeline board requires JavaScript. Switch to the List view.', 'vakanssi' ); ?></p></noscript>
			<?php else : ?>
				<?php
				$group     = self::current_group();
					$table = 'person' === $group
						? new PeopleListTable( $this->stages )
						: new CandidatesListTable( $this->stages );
				$table->prepare_items();
				$this->candidate_notice();
				$this->filter_bar( $group );
				?>
				<form method="get">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>" />
					<input type="hidden" name="view" value="list" />
						<?php $this->hidden_filters( $group ); ?>
					<?php
										// WP_List_Table::print_column_headers() builds its sortable column-header
					// links directly from $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'] (it
					// only ever strips 'paged' from that) — it does NOT consult
					// wp_removable_query_args(); that list only feeds wp_admin_canonical_url()'s
					// admin_head history.replaceState of the address bar. So the consumed
					// ?open={id} drawer deep-link, already removed from the address bar by our
					// footer JS, would still be baked into every sort-header link unless we
					// strip it from REQUEST_URI ourselves before the table renders.
					//
					// This does NOT touch the browser's address bar — that was already handled
					// by wp_admin_canonical_url() on admin_head, before our footer JS reads
					// location.search to open the drawer. Mutating REQUEST_URI here only
					// affects the server-side URL WP_List_Table is about to bake into its
					// header/pagination links.
					// Scoped: the URI is put back immediately after the table renders,
					// so nothing later in the request (core's own admin_footer, another
					// plugin) sees the drawer deep-link removed.
					//
					// Read through esc_url_raw(), which keeps percent-encoded octets.
					// sanitize_text_field() strips every %xx, so a search for "a+b"
					// (s=a%2Bb) or in Hebrew lost its query in every paging and sort
					// link.
					$vakanssi_original_uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
					$_SERVER['REQUEST_URI'] = remove_query_arg( array( 'open', 'vakanssi_open' ), $vakanssi_original_uri );
					$table->display();
					$_SERVER['REQUEST_URI'] = $vakanssi_original_uri;
					?>
				</form>
				<?php // Progressive-enhancement mount: opens the candidate drawer over this list (see assets/js/pipeline.js's ListDrawerHost) without navigating away. A no-op when JavaScript is unavailable — the name link above still points at the board deep link. ?>
				<div id="vakanssi-list-drawer-root"></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the Pipeline/List segmented toggle, carrying current filters across a switch.
	 *
	 * @param string $current Active view ('board'|'list').
	 * @return void
	 */
	private function view_switch( $current ) {
		$carry = array();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only nav; values re-sanitised.
		foreach ( array( 'job', 'stage', 's', 'candidate' ) as $key ) {
			if ( ! isset( $_GET[ $key ] ) || ! is_scalar( $_GET[ $key ] ) ) {
				continue;
			}
			// Ids are read as the list reads them (absint), so a link carries the filter the list applied.
			$value = 's' === $key ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : absint( wp_unslash( $_GET[ $key ] ) );
			if ( '' !== $value && 0 !== $value ) {
				$carry[ $key ] = $value;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$base = array_merge( array( 'page' => self::SLUG ), $carry );
		$tabs = array(
			'board' => __( 'Pipeline view', 'vakanssi' ),
			'list'  => __( 'List view', 'vakanssi' ),
		);
		echo '<div class="vakanssi-viewswitch">';
		foreach ( $tabs as $key => $label ) {
			$url = wp_nonce_url(
				add_query_arg( array_merge( $base, array( 'view' => $key ) ), admin_url( 'admin.php' ) ),
				self::VIEW_PREF_ACTION
			);
			// aria-current="page" (not aria-pressed, which is a toggle-BUTTON state)
			// marks the active tab: these are navigation links, not buttons.
			printf(
				'<a href="%s" class="vakanssi-viewswitch__btn%s"%s>%s</a>',
				esc_url( $url ),
				$key === $current ? ' is-active' : '',
				$key === $current ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</div>';
	}

	/**
	 * When the list is filtered to a single candidate (the drawer's "See all N
	 * applications" cross-link), show who it is + a link back to everything.
	 *
	 * The `candidate` id is raw user input and this notice prints a person's
	 * NAME, so it is checked before it is read. The gate is the same one the
	 * list uses: an application of theirs under the list's own filter. So the
	 * notice can only ever name someone whose applications the list below
	 * shows, and the two can never disagree.
	 *
	 * @return void
	 */
	private function candidate_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$candidate = isset( $_GET['candidate'] ) ? absint( wp_unslash( $_GET['candidate'] ) ) : 0;
		if ( $candidate <= 0 || ! $this->candidate_listed( $candidate ) ) {
			return;
		}

		$row  = ( new CandidateRepository() )->find( $candidate );
		$name = $row ? trim( $row['first_name'] . ' ' . $row['last_name'] ) : '';
		if ( '' === $name ) {
			$name = __( 'this candidate', 'vakanssi' );
		}

		printf(
			'<div class="notice notice-info vakanssi-candidate-filter"><p>%s <a href="%s">%s</a></p></div>',
			esc_html( sprintf( /* translators: %s: candidate name. */ __( 'Showing all applications from %s.', 'vakanssi' ), $name ) ),
			esc_url(
				add_query_arg(
					array(
						'page' => self::SLUG,
						'view' => 'list',
					),
					admin_url( 'admin.php' )
				)
			),
			esc_html__( 'Show all applications', 'vakanssi' )
		);
	}

	/**
	 * Whether the inbox lists any application of this candidate for the
	 * current user: the gate {@see candidate_notice()} reads before it prints
	 * a name.
	 *
	 * @param int $candidate Candidate id.
	 * @return bool
	 */
	private function candidate_listed( $candidate ) {
		global $wpdb;

		$apps = vakanssi_table( 'applications' );

		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i a WHERE a.candidate_id = %d LIMIT 1', $apps, $candidate ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
	}

	/**
	 * The unified List filter bar — mirrors the board's bar (search + Job [+
	 * Stage] + a "Group by person" toggle + Export) so the two views read as one
	 * screen. A GET form, separate sibling of the table's bulk-action form. The
	 * selects auto-submit (assets/js/candidates.js); Enter in the search submits.
	 *
	 * @param string $group Active grouping ('person'|'').
	 * @return void
	 */
	private function filter_bar( $group ) {
		$grouped = 'person' === $group;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters; values re-sanitised.
		$search    = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';
		$job       = isset( $_GET['job'] ) ? absint( wp_unslash( $_GET['job'] ) ) : 0;
		$stage     = isset( $_GET['stage'] ) ? absint( wp_unslash( $_GET['stage'] ) ) : 0;
		$candidate = isset( $_GET['candidate'] ) ? absint( wp_unslash( $_GET['candidate'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		?>
		<form class="vakanssi-filterbar" method="get">
			<?php wp_nonce_field( self::VIEW_PREF_ACTION, '_wpnonce', false ); ?>
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>" />
			<input type="hidden" name="view" value="list" />
			<?php if ( $candidate > 0 ) : ?>
				<input type="hidden" name="candidate" value="<?php echo esc_attr( (string) $candidate ); ?>" />
			<?php endif; ?>
			<div class="vakanssi-searchwrap">
				<?php $this->search_icon(); ?>
				<label class="screen-reader-text" for="vakanssi-list-search"><?php esc_html_e( 'Search candidates', 'vakanssi' ); ?></label>
				<input id="vakanssi-list-search" type="search" name="s" class="vakanssi-search" placeholder="<?php esc_attr_e( 'Search name or email…', 'vakanssi' ); ?>" value="<?php echo esc_attr( $search ); ?>" />
				<?php if ( '' !== $search ) : ?>
					<button type="button" class="vakanssi-search-clear" data-vakanssi-clear="1" aria-label="<?php esc_attr_e( 'Clear search', 'vakanssi' ); ?>">&times;</button>
				<?php endif; ?>
			</div>
			<?php
			// The job/stage selectors show in BOTH modes: grouped mode honours the
			// same filters, and hiding the controls used to drop `job`/`stage` from
			// this GET form entirely — so ticking "Group by person" silently threw
			// the recruiter's active job filter away.
			?>
				<div class="vakanssi-filter-job">
					<label for="vakanssi-list-job"><?php esc_html_e( 'Job', 'vakanssi' ); ?></label>
					<select id="vakanssi-list-job" name="job" class="vakanssi-autosubmit">
						<option value="0"><?php esc_html_e( 'All jobs', 'vakanssi' ); ?></option>
						<?php foreach ( JobOptions::for_selector() as $opt ) : ?>
							<option value="<?php echo esc_attr( (string) $opt['id'] ); ?>" <?php selected( $job, $opt['id'] ); ?>><?php echo esc_html( $opt['label'] ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="vakanssi-filter-job">
					<label for="vakanssi-list-stage"><?php esc_html_e( 'Stage', 'vakanssi' ); ?></label>
					<select id="vakanssi-list-stage" name="stage" class="vakanssi-autosubmit">
						<option value="0"><?php esc_html_e( 'All stages', 'vakanssi' ); ?></option>
						<?php foreach ( $this->stages->for_job( $job ) as $s ) : ?>
							<option value="<?php echo esc_attr( (string) $s['id'] ); ?>" <?php selected( $stage, $s['id'] ); ?>><?php echo esc_html( $s['name'] ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
			<div class="vakanssi-filter-end">
				<label class="vakanssi-show-closed">
					<input type="hidden" name="group" value="flat" />
					<input type="checkbox" name="group" value="person" class="vakanssi-autosubmit" <?php checked( $grouped ); ?> />
					<?php esc_html_e( 'Group by person', 'vakanssi' ); ?>
				</label>
				<?php if ( current_user_can( Capabilities::EXPORT_DATA ) ) : ?>
					<a class="button" href="<?php echo esc_url( ApplicationsExport::url() ); ?>"><?php esc_html_e( 'Export CSV', 'vakanssi' ); ?></a>
				<?php endif; ?>
				<button type="submit" class="screen-reader-text"><?php esc_html_e( 'Apply filters', 'vakanssi' ); ?></button>
			</div>
		</form>
		<?php
	}

	/**
	 * The search field's leading magnifier (inline SVG; static, no dynamic data).
	 *
	 * @return void
	 */
	private function search_icon() {
		echo '<svg class="vakanssi-icon vakanssi-search-icon" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="11" cy="11" r="8"></circle><path d="M21 21l-4.3-4.3"></path></svg>';
	}

	/**
	 * Hidden inputs mirroring the active filters, so the table's bulk-action form
	 * (a separate GET form) preserves the filter context across a bulk redirect.
	 *
	 * @param string $group Active grouping ('person'|'').
	 * @return void
	 */
	private function hidden_filters( $group ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only; re-sanitised.
		foreach ( array( 'job', 'stage', 's', 'candidate' ) as $key ) {
			if ( ! isset( $_GET[ $key ] ) || ! is_scalar( $_GET[ $key ] ) ) {
				continue;
			}
			$value = 's' === $key ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : absint( wp_unslash( $_GET[ $key ] ) );
			if ( '' !== $value && 0 !== $value ) {
				printf( '<input type="hidden" name="%s" value="%s" />', esc_attr( $key ), esc_attr( (string) $value ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( 'person' === $group ) {
			echo '<input type="hidden" name="group" value="person" />';
		}
	}

	/**
	 * Process a bulk action (move / delete), then redirect.
	 *
	 * @param string $action Bulk action key.
	 * @return void
	 */
	private function handle_bulk( $action ) {
		check_admin_referer( 'bulk-vakanssi-applications' );

		$ids = isset( $_REQUEST['application'] ) ? array_map( 'absint', (array) wp_unslash( $_REQUEST['application'] ) ) : array();
		$ids = array_filter( $ids );
		if ( empty( $ids ) ) {
			$this->redirect( array() );
		}

		$user = get_current_user_id();

		if ( 0 === strpos( $action, 'move_' ) ) {
			if ( ! $this->authz->can( $user, 'move_application' ) ) {
				wp_die( esc_html__( 'You do not have permission to move applications.', 'vakanssi' ), '', array( 'response' => 403 ) );
			}
			// Re-check EVERY selected id against the policy (object-level scoping),
			// not just the blanket capability above.
			$stage_id = absint( substr( $action, 5 ) );
			$count    = 0;
			foreach ( $this->authz->filter_allowed( $user, 'move_application', $ids ) as $id ) {
				if ( true === $this->pipeline->move( $id, $stage_id ) ) {
					++$count;
				}
			}
			$this->redirect( array( 'moved' => $count ) );
		}

		if ( 'delete' === $action ) {
			if ( ! $this->authz->can( $user, 'delete_application' ) ) {
				wp_die( esc_html__( 'You do not have permission to delete applications.', 'vakanssi' ), '', array( 'response' => 403 ) );
			}
			// `delete()` can now return false while the application is KEPT
			// (a stored file's bytes could not be removed — see
			// ApplicationService::delete()), not only when it was already
			// gone. Track that separately so the notice below surfaces it
			// instead of silently reporting a lower success count.
			$count    = 0;
			$retained = 0;
			$storage  = 0;
			foreach ( $this->authz->filter_allowed( $user, 'delete_application', $ids ) as $id ) {
				if ( $this->applications->delete( $id ) ) {
					++$count;
				} elseif ( ( new \Vakanssi\Database\Repositories\ApplicationRepository() )->find( $id ) ) {
					// Only an application still there was kept; one already
					// gone (a teammate deleted it first, a stale tab) is not.
					// An invalid storage location is counted apart: file
					// permissions are not its cause, so the notice says so.
					if ( $this->applications->storage_location_blocked() ) {
						++$storage;
					} else {
						++$retained;
					}
				}
			}
			$this->redirect(
				array(
					'deleted'         => $count,
					'delete_retained' => $retained,
					'delete_storage'  => $storage,
				)
			);
		}

		/**
		 * Let a module handle a custom bulk action. A handler returns an
		 * array of result args (used for the redirect + notice) or null to pass.
		 * The handler is responsible for its own capability + object-scope checks.
		 *
		 * @param array<string, int>|null $result Result args, or null to pass.
		 * @param string                  $action Bulk action key.
		 * @param int[]                   $ids    Selected application ids.
		 * @param int                     $user   Current user id.
		 */
		$result = apply_filters( 'vakanssi/pipeline/bulk_result', null, $action, $ids, $user );
		if ( is_array( $result ) ) {
			$this->redirect( $result );
		}

		$this->redirect( array() );
	}

	/**
	 * Redirect back to the inbox, preserving filters and adding a result arg.
	 *
	 * @param array<string, int> $args Result args.
	 * @return void
	 */
	private function redirect( array $args ) {
		$base = array( 'page' => self::SLUG );
		// Preserving list filters across a redirect; values are sanitised and this is not a state change.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- carries the list filters (job, stage, candidate as absint() ids; s via sanitize_text_field()) into the redirect; every caller of redirect() is in handle_bulk(), after check_admin_referer().
		foreach ( array( 'job', 'stage', 's', 'candidate' ) as $key ) {
			if ( ! isset( $_REQUEST[ $key ] ) || ! is_scalar( $_REQUEST[ $key ] ) ) {
				continue;
			}
			$value = 's' === $key ? sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) ) : absint( wp_unslash( $_REQUEST[ $key ] ) );
			if ( '' !== $value && 0 !== $value ) {
				$base[ $key ] = $value;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		wp_safe_redirect( add_query_arg( array_merge( $base, $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Show a success notice after a bulk action.
	 *
	 * @return void
	 */
	private function result_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only counts for the bulk-action notice, absint()ed; nothing is written.
		$moved           = isset( $_GET['moved'] ) ? absint( $_GET['moved'] ) : 0;
		$deleted         = isset( $_GET['deleted'] ) ? absint( $_GET['deleted'] ) : 0;
		$delete_retained = isset( $_GET['delete_retained'] ) ? absint( $_GET['delete_retained'] ) : 0;
		$delete_storage  = isset( $_GET['delete_storage'] ) ? absint( $_GET['delete_storage'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $moved > 0 ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html( sprintf( /* translators: %d: count. */ _n( '%d application moved.', '%d applications moved.', $moved, 'vakanssi' ), $moved ) )
			);
		}
		if ( $deleted > 0 ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html( sprintf( /* translators: %d: count. */ _n( '%d application deleted.', '%d applications deleted.', $deleted, 'vakanssi' ), $deleted ) )
			);
		}
		// A retained/failed count means at least one application was KEPT:
		// a stored file could not be removed, or the delete could not run
		// right now (a lock wait or a failed query; see
		// ApplicationService::delete()). Surface it rather than let the
		// success notice above silently under-report what happened.
		if ( $delete_retained > 0 ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %d: count of applications kept because they could not be deleted (a stored file could not be removed, or the delete could not run right now). */
						_n(
							'%d application could not be deleted and was kept. Try again; if it is kept again, check that the server can delete files in the candidate file folder.',
							'%d applications could not be deleted and were kept. Try again; if they are kept again, check that the server can delete files in the candidate file folder.',
							$delete_retained,
							'vakanssi'
						),
						$delete_retained
					)
				)
			);
		}

		// Kept because the storage location is not valid: the same cause and
		// fix as the single delete (ApplicationsController::destroy()).
		if ( $delete_storage > 0 ) {
			printf(
				'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %d: count of applications kept because the storage location is not valid. */
						_n(
							'%d application was kept because the storage location for candidate files is not valid, so its CV could not be deleted. Fix it (see Tools, Site Health), then try again.',
							'%d applications were kept because the storage location for candidate files is not valid, so their CVs could not be deleted. Fix it (see Tools, Site Health), then try again.',
							$delete_storage,
							'vakanssi'
						),
						$delete_storage
					)
				)
			);
		}

		/**
		 * Emit result notices for custom bulk actions (handlers read their own
		 * result query arg here).
		 */
		do_action( 'vakanssi/pipeline/result_notice' );
	}
}
