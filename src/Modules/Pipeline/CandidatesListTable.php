<?php
/**
 * Candidate inbox list table.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Database\Repositories\FileRepository;
use Vakanssi\Modules\Intake\DownloadEndpoint;
use Vakanssi\Modules\Jobs\JobPostType;
use Vakanssi\Security\Capabilities;
use Vakanssi\Support\BulkActionLabels;
use Vakanssi\Support\JobTitle;
use Vakanssi\Support\Monogram;
use Vakanssi\Support\Svg;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( '\WP_List_Table' ) ) {
	// Canonical WP idiom for loading WP_List_Table; admin_url() returns a URL, not a filesystem path.
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Renders the candidate inbox over the custom applications + candidates tables.
 *
 * Standard WP_List_Table ergonomics (pagination, sortable columns, bulk actions,
 * filters, search) backed by direct, prepared `$wpdb` queries against the custom
 * tables — no postmeta joins.
 */
class CandidatesListTable extends \WP_List_Table {

	/**
	 * Stage service (for stage labels/colours).
	 *
	 * @var StageService
	 */
	private $stages;

	/**
	 * Stage map for the current job filter (id => stage row).
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $stage_map = array();

	/**
	 * First CV file for each row on the current page (application id => file row,
	 * or null when there is none), primed once in prepare_items() so cv_link()
	 * never queries per row.
	 *
	 * @var array<int, array<string, mixed>|null>
	 */
	private $file_map = array();

	/**
	 * Whether each job on the current page still exists (job id => bool),
	 * settled once in prepare_items() so the job column never looks a job up
	 * per row. WordPress caches only the posts it found, so a deleted job's
	 * rows would each query the posts table again.
	 *
	 * @var array<int, bool>
	 */
	private $job_exists = array();

	/**
	 * Constructor.
	 *
	 * @param StageService $stages Stage service.
	 */
	public function __construct( StageService $stages ) {
		$this->stages = $stages;

		parent::__construct(
			array(
				'singular' => 'application',
				// Prefixed: core builds the bulk nonce action ('bulk-' . plural)
				// and the table's class from it.
				'plural'   => 'vakanssi-applications',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		$columns            = array(
			'cb'        => '<input type="checkbox" />',
			'candidate' => __( 'Candidate', 'vakanssi' ),
			'job'       => __( 'Job', 'vakanssi' ),
			'stage'     => __( 'Stage', 'vakanssi' ),
		);
		$columns['rating']  = __( 'Rating', 'vakanssi' );
		$columns['cv']      = __( 'CV', 'vakanssi' );
		$columns['applied'] = _x( 'Applied', 'date the candidate applied', 'vakanssi' );

		return $columns;
	}

	/**
	 * Sortable columns.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	protected function get_sortable_columns() {
		$sortable           = array(
			'candidate' => array( 'last_name', false ),
			'applied'   => array( 'created_at', true ),
		);
		$sortable['rating'] = array( 'rating', false );

		return $sortable;
	}

	/**
	 * Bulk actions: move to each stage + delete (if permitted).
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions() {
		$actions = array();
		if ( current_user_can( Capabilities::MOVE_APPLICATION ) ) {
			foreach ( $this->stages->for_job( $this->current_job() ) as $stage ) {
				/* translators: %s: stage name. */
				$actions[ 'move_' . (int) $stage['id'] ] = sprintf( __( 'Move to: %s', 'vakanssi' ), $stage['name'] );
			}
		}

		if ( current_user_can( Capabilities::DELETE_APPLICATION ) ) {
			$actions['delete'] = __( 'Delete permanently', 'vakanssi' );
		}

		/**
		 * Extend the applications-list bulk actions. Modules add their own; a
		 * matching handler must hook `vakanssi/pipeline/bulk_result`.
		 *
		 * @param array<string, string> $actions Action key => label.
		 * @param int                    $job     Current job filter (0 = all).
		 */
		return BulkActionLabels::escape( apply_filters( 'vakanssi/pipeline/bulk_actions', $actions, $this->current_job() ) );
	}

	/**
	 * Prepare items: query the custom tables with filters, search, pagination.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'candidate' );
		$this->stage_map       = $this->stages->map_for_job( $this->current_job() );

		$per_page = 25;
		$page     = max( 1, $this->get_pagenum() );
		$offset   = ( $page - 1 ) * $per_page;

		list( $total, $this->items ) = $this->query_page( $per_page, $offset );

		// Prime every row's CV in one query — cv_link() used to run one query per
		// rendered row. Rows with no file are primed as null so they don't fall back.
		$row_ids        = array_map( 'intval', wp_list_pluck( (array) $this->items, 'id' ) );
		$this->file_map = ( new FileRepository() )->first_for_applications( $row_ids ) + array_fill_keys( $row_ids, null );

		// Load every job on the page in one query for the job column's title and
		// edit link. A job that is gone is looked up once here, not once per row.
		$job_ids = array_values( array_unique( array_filter( array_map( 'intval', wp_list_pluck( (array) $this->items, 'job_id' ) ) ) ) );
		if ( array() !== $job_ids ) {
			_prime_post_caches( $job_ids, false, false );
		}
		$this->job_exists = array();
		foreach ( $job_ids as $job_id ) {
			$this->job_exists[ $job_id ] = null !== get_post( $job_id );
		}

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);
	}

	/**
	 * One page of applications under the request's filters, search and sort,
	 * and how many match in all.
	 *
	 * The filter predicates are the ones {@see ApplicationsQuery} documents,
	 * each always present and switched off by its own value, so both
	 * statements are written out in full. The sort column comes from an
	 * allowlist and is bound with %i; ASC and DESC are two statements.
	 *
	 * @param int $per_page Rows per page.
	 * @param int $offset   Rows to skip.
	 * @return array{0: int, 1: array<int, array<string, mixed>>}
	 */
	private function query_page( $per_page, $offset ) {
		global $wpdb;

		$apps       = vakanssi_table( 'applications' );
		$candidates = vakanssi_table( 'candidates' );
		$meta       = vakanssi_table( 'application_meta' );
		$key        = ViewTracker::META_KEY;

		$f = ApplicationsQuery::filters( $this->filter_args() );

		list( $alias, $column, $ascending ) = $this->sort();

		// Three shapes, so each keeps the plan its clause-by-clause statement
		// had. A statement that names a.job_id or a.stage_id cannot count off
		// the candidate_id index even when those predicates fold away, and
		// with no application filter that index scan is the cheapest count
		// (EXPLAIN on a 30,000-application site: index scan before, table scan
		// with the full predicate set).
		if ( ! $f['job'] && ! $f['candidate'] && ! $f['stage'] && '' === $f['search'] ) {
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i a LEFT JOIN %i c ON a.candidate_id = c.id', $apps, $candidates ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications and vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
		} elseif ( ! $f['job'] && ! $f['candidate'] && ! $f['stage'] ) {
			$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications and vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i a LEFT JOIN %i c ON a.candidate_id = c.id
					WHERE ( %s = '' OR c.email LIKE %s
						OR ( %d = 0 AND ( c.first_name LIKE %s OR c.last_name LIKE %s ) )
						OR ( %d = 1 AND ( CONCAT_WS(' ', c.first_name, c.last_name) LIKE %s OR CONCAT_WS(' ', c.last_name, c.first_name) LIKE %s ) ) )",
					array( $apps, $candidates, $f['search'], $f['like'], $f['spaced'], $f['like'], $f['like'], $f['spaced'], $f['like'], $f['like'] )
				)
			);
		} else {
			$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications and vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i a LEFT JOIN %i c ON a.candidate_id = c.id
					WHERE ( %d = 0 OR a.job_id = %d )
						AND ( %d = 0 OR a.candidate_id = %d )
						AND ( %d = 0 OR a.stage_id = %d )
						AND ( %s = '' OR c.email LIKE %s
							OR ( %d = 0 AND ( c.first_name LIKE %s OR c.last_name LIKE %s ) )
							OR ( %d = 1 AND ( CONCAT_WS(' ', c.first_name, c.last_name) LIKE %s OR CONCAT_WS(' ', c.last_name, c.first_name) LIKE %s ) ) )",
					array( $apps, $candidates, $f['job'], $f['job'], $f['candidate'], $f['candidate'], $f['stage'], $f['stage'], $f['search'], $f['like'], $f['spaced'], $f['like'], $f['like'], $f['spaced'], $f['like'], $f['like'] )
				)
			);
		}

		if ( $ascending ) {
			$items = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications, vakanssi_candidates and vakanssi_application_meta; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare(
					"SELECT a.*, c.first_name, c.last_name, c.email, c.details_version AS candidate_details_version, (a.status = 'active' AND a.anonymized_at IS NULL AND NOT EXISTS(SELECT 1 FROM %i m WHERE m.application_id = a.id AND m.meta_key = %s)) AS is_new, (SELECT COUNT(*) FROM %i a2 WHERE a2.candidate_id = a.candidate_id AND a.candidate_id > 0 AND a2.id <> a.id) AS related_count FROM %i a LEFT JOIN %i c ON a.candidate_id = c.id
					WHERE ( %d = 0 OR a.job_id = %d )
						AND ( %d = 0 OR a.candidate_id = %d )
						AND ( %d = 0 OR a.stage_id = %d )
						AND ( %s = '' OR c.email LIKE %s
							OR ( %d = 0 AND ( c.first_name LIKE %s OR c.last_name LIKE %s ) )
							OR ( %d = 1 AND ( CONCAT_WS(' ', c.first_name, c.last_name) LIKE %s OR CONCAT_WS(' ', c.last_name, c.first_name) LIKE %s ) ) )
					ORDER BY %i.%i ASC, a.id DESC LIMIT %d OFFSET %d",
					array( $meta, $key, $apps, $apps, $candidates, $f['job'], $f['job'], $f['candidate'], $f['candidate'], $f['stage'], $f['stage'], $f['search'], $f['like'], $f['spaced'], $f['like'], $f['like'], $f['spaced'], $f['like'], $f['like'], $alias, $column, $per_page, $offset )
				),
				ARRAY_A
			);
		} else {
			$items = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications, vakanssi_candidates and vakanssi_application_meta; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare(
					"SELECT a.*, c.first_name, c.last_name, c.email, c.details_version AS candidate_details_version, (a.status = 'active' AND a.anonymized_at IS NULL AND NOT EXISTS(SELECT 1 FROM %i m WHERE m.application_id = a.id AND m.meta_key = %s)) AS is_new, (SELECT COUNT(*) FROM %i a2 WHERE a2.candidate_id = a.candidate_id AND a.candidate_id > 0 AND a2.id <> a.id) AS related_count FROM %i a LEFT JOIN %i c ON a.candidate_id = c.id
					WHERE ( %d = 0 OR a.job_id = %d )
						AND ( %d = 0 OR a.candidate_id = %d )
						AND ( %d = 0 OR a.stage_id = %d )
						AND ( %s = '' OR c.email LIKE %s
							OR ( %d = 0 AND ( c.first_name LIKE %s OR c.last_name LIKE %s ) )
							OR ( %d = 1 AND ( CONCAT_WS(' ', c.first_name, c.last_name) LIKE %s OR CONCAT_WS(' ', c.last_name, c.first_name) LIKE %s ) ) )
					ORDER BY %i.%i DESC, a.id DESC LIMIT %d OFFSET %d",
					array( $meta, $key, $apps, $apps, $candidates, $f['job'], $f['job'], $f['candidate'], $f['candidate'], $f['stage'], $f['stage'], $f['search'], $f['like'], $f['spaced'], $f['like'], $f['like'], $f['spaced'], $f['like'], $f['like'], $alias, $column, $per_page, $offset )
				),
				ARRAY_A
			);
		}

		return array( $total, $items );
	}

	/**
	 * The request's filters, in the shape {@see ApplicationsQuery::filters()}
	 * reads. The CSV export shares the exact same semantics.
	 *
	 * @return array<string, mixed>
	 */
	private function filter_args() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$stage     = isset( $_GET['stage'] ) ? absint( wp_unslash( $_GET['stage'] ) ) : 0;
		$search    = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';
		$candidate = isset( $_GET['candidate'] ) ? absint( wp_unslash( $_GET['candidate'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return array(
			'job'       => $this->current_job(),
			'stage'     => $stage,
			'search'    => $search,
			'candidate' => $candidate,
		);
	}

	/**
	 * The request's sort, from an allowlist: the column's table alias, the
	 * column, and whether it ascends. Both names are bound with %i; only the
	 * direction picks between two statements.
	 *
	 * @return array{0: string, 1: string, 2: bool}
	 */
	private function sort() {
		$columns = array(
			'last_name'  => array( 'c', 'last_name' ),
			'created_at' => array( 'a', 'created_at' ),
			'rating'     => array( 'a', 'rating' ),
		);

		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'created_at'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only sort column, sanitize_key()d and looked up in the $columns allowlist; no write on this path.
		$column  = isset( $columns[ $orderby ] ) ? $columns[ $orderby ] : $columns['created_at'];

		$order = ( isset( $_GET['order'] ) && 'asc' === strtolower( sanitize_key( wp_unslash( $_GET['order'] ) ) ) ) ? 'ASC' : 'DESC'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only sort direction, reduced to ASC or DESC; no write on this path.

		return array( $column[0], $column[1], 'ASC' === $order );
	}

	/**
	 * The current job filter.
	 *
	 * @return int
	 */
	private function current_job() {
		return isset( $_GET['job'] ) ? absint( wp_unslash( $_GET['job'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only job filter, absint()ed; no write on this path.
	}

	/**
	 * Checkbox column.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	public function column_cb( $item ) {
		// The row's versions, so live updates in the List view can tell a
		// newer stage or name from one this page already shows (pipeline.js).
		return sprintf(
			'<input type="checkbox" name="application[]" value="%d" data-stage-version="%d" data-details-key="%d.%d" />',
			(int) $item['id'],
			isset( $item['stage_version'] ) ? (int) $item['stage_version'] : 0,
			isset( $item['details_version'] ) ? (int) $item['details_version'] : 0,
			isset( $item['candidate_details_version'] ) ? (int) $item['candidate_details_version'] : 0
		);
	}

	/**
	 * Tag unviewed applications' rows so CSS can mark them "new".
	 *
	 * @param array<string, mixed> $item Row.
	 * @return void
	 */
	public function single_row( $item ) {
		if ( empty( $item['is_new'] ) ) {
			parent::single_row( $item );
			return;
		}

		echo '<tr class="vakanssi-row--new">';
		$this->single_row_columns( $item );
		echo '</tr>';
	}

	/**
	 * Candidate column (name + email + row actions).
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	public function column_candidate( $item ) {
		$name = trim( $item['first_name'] . ' ' . $item['last_name'] );
		// The initials come from the stored name, as ApplicationShape builds
		// them for the board and the List's live updates: a nameless row
		// read "(N" here and "?" everywhere else.
		$initials_from = $name;
		if ( '' === $name ) {
			$name = __( '(no name)', 'vakanssi' );
		}

		$url       = add_query_arg(
			array(
				'page' => InboxPage::SLUG,
				'view' => 'board',
				'open' => (int) $item['id'],
			),
			admin_url( 'admin.php' )
		);
		$name_html = sprintf( '<a href="%s"><strong>%s</strong></a>', esc_url( $url ), esc_html( $name ) );

		if ( ! empty( $item['is_new'] ) ) {
			$name_html .= '<span class="screen-reader-text vakanssi-row-new-label">' . esc_html__( 'New, not yet viewed', 'vakanssi' ) . '</span>';
		}

		if ( 'withdrawn' === ( isset( $item['status'] ) ? (string) $item['status'] : '' ) ) {
			// The same pill as the board card, leaving arrow included (see
			// withdrawnIcon() in assets/js/pipeline.js), so the status is not
			// told by its words and colour alone.
			$name_html .= ' <span class="vakanssi-row-withdrawn">'
				. '<svg class="vakanssi-withdrawn-icon" viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path><path d="M16 17l5-5-5-5"></path><path d="M21 12H9"></path></svg>'
				. esc_html__( 'Withdrawn', 'vakanssi' ) . '</span>';
		}

		// Cross-application hint: this person has other applications. Quiet marker
		// only — the interaction (opening those applications) lives in the drawer.
		$related = isset( $item['related_count'] ) ? (int) $item['related_count'] : 0;
		if ( $related > 0 ) {
			$related_label = sprintf(
				/* translators: %d: number of other applications by this person. */
				_n( '%d other application by this person', '%d other applications by this person', $related, 'vakanssi' ),
				$related
			);

			// Named like the board card's "+N": role="img" makes the
			// aria-label its name (a screen reader otherwise hears only
			// "+2"), and the title stays as the tooltip. The inner dir="ltr"
			// keeps "+N" from showing as "N+" on a right-to-left page, while
			// the styled span keeps the page's direction (the same pattern as
			// the board card's "+N").
			$name_html .= sprintf(
				' <span class="vakanssi-row-related" role="img" aria-label="%1$s" title="%1$s"><span dir="ltr">%2$s</span></span>',
				esc_attr( $related_label ),
				esc_html( sprintf( '+%d', $related ) )
			);
		}

		/**
		 * Filter the quiet markers appended after a candidate's name in the List
		 * view, beside the built-in "Withdrawn" and repeat-applicant markers.
		 *
		 * For application-level flags a recruiter has to see while triaging a
		 * page of applicants, without opening each one. The board card
		 * equivalent is the JS filter `vakanssi.pipeline.card_markers`.
		 *
		 * Callbacks return **already-escaped HTML** strings. Each marker is
		 * printed through wp_kses() with {@see self::marker_allowed_html()}
		 * (span, abbr, strong, em, small; class, title and aria attributes),
		 * so anything else is removed. Keep each marker to a word or two,
		 * since it shares a table cell with the name, the email and the
		 * monogram.
		 *
		 * `$items` is the whole page of rows, passed so a callback that needs a
		 * per-application lookup can prime it in one query on the first row
		 * rather than running one query per row.
		 *
		 * @since 0.33.43
		 *
		 * @param array<int, string>              $markers Escaped HTML markers. Empty by default.
		 * @param array<string, mixed>            $item    The row being rendered.
		 * @param array<int, array<string,mixed>> $items   Every row on this page.
		 */
		$markers = (array) apply_filters( 'vakanssi/pipeline/list_row_markers', array(), $item, (array) $this->items );
		foreach ( $markers as $marker ) {
			if ( is_string( $marker ) && '' !== $marker ) {
				// Filter output: escaped here, where it joins the printed cell.
				$name_html .= ' ' . wp_kses( Svg::strip_unsafe_elements( $marker ), self::marker_allowed_html() );
			}
		}

		// esc_url() for the href (it enforces the allowed-protocol list), esc_html()
		// for the link text — esc_attr() alone is the wrong tool for a URL attribute.
		$email = $item['email']
			? sprintf(
				'<br /><a href="%1$s">%2$s</a>',
				esc_url( 'mailto:' . $item['email'] ),
				esc_html( $item['email'] )
			)
			: '';

		// Candidate initials monogram (avatar fallback) — same colour/initials as
		// the board card for the same person, so repeat applicants are easy to spot.
		$mono      = Monogram::for_candidate( (int) $item['candidate_id'], $initials_from );
		$mono_html = sprintf(
			'<span class="vakanssi-monogram" aria-hidden="true" style="background:%1$s;color:%2$s;">%3$s</span>',
			esc_attr( $mono['bg'] ),
			esc_attr( $mono['fg'] ),
			esc_html( $mono['initials'] )
		);

		$actions = array();
		$cv      = $this->cv_link( (int) $item['id'] );
		if ( $cv ) {
			$actions['cv'] = $cv;
		}
		$actions['print'] = sprintf(
			'<a href="%s" target="_blank" rel="noopener">%s</a>',
			esc_url( ApplicationSheet::url( (int) $item['id'] ) ),
			esc_html__( 'Print', 'vakanssi' )
		);

		return '<div class="vakanssi-cand-cell">' . $mono_html
			. '<div class="vakanssi-cand-text">' . $name_html . $email . $this->row_actions( $actions ) . '</div>'
			. '</div>';
	}

	/**
	 * The markup a `vakanssi/pipeline/list_row_markers` marker may carry.
	 *
	 * A quiet inline label: a `<span class title>`, a word in
	 * `<strong>`/`<em>`/`<small>`, or an `<abbr title>` is what fits beside a
	 * name.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function marker_allowed_html() {
		$aria = array(
			'class'       => true,
			'title'       => true,
			'aria-label'  => true,
			'aria-hidden' => true,
		);

		return array(
			'span'   => $aria,
			'abbr'   => array( 'title' => true ),
			'strong' => array( 'class' => true ),
			'em'     => array( 'class' => true ),
			'small'  => array( 'class' => true ),
		);
	}

	/**
	 * Job column.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	public function column_job( $item ) {
		$job_id = (int) $item['job_id'];
		// Settled in prepare_items(); a row rendered without it is looked up.
		$exists = isset( $this->job_exists[ $job_id ] ) ? $this->job_exists[ $job_id ] : ( $job_id && null !== get_post( $job_id ) );

		$title = JobTitle::for_job( $item['job_title'], $job_id );

		if ( $exists && current_user_can( Capabilities::MANAGE_JOBS ) ) {
			$edit = get_edit_post_link( $job_id );
			if ( $edit ) {
				return sprintf( '<a href="%s">%s</a>', esc_url( $edit ), esc_html( $title ) );
			}
		}

		return esc_html( $title );
	}

	/**
	 * Stage column (colored badge).
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	public function column_stage( $item ) {
		$stage_id = (int) $item['stage_id'];
		$stage    = isset( $this->stage_map[ $stage_id ] ) ? $this->stage_map[ $stage_id ] : null;

		if ( ! $stage ) {
			return '<span class="vakanssi-stage-badge">' . esc_html__( 'New', 'vakanssi' ) . '</span>';
		}

		return sprintf(
			'<span class="vakanssi-stage-badge" style="background:%s">%s</span>',
			esc_attr( $stage['color'] ? $stage['color'] : '#29524c' ),
			esc_html( $stage['name'] )
		);
	}

	/**
	 * Rating column.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	public function column_rating( $item ) {
		$rating = max( 0, min( 4, (int) $item['rating'] ) );

		return $rating > 0 ? esc_html( str_repeat( '★', $rating ) . str_repeat( '☆', 4 - $rating ) ) : '—';
	}

	/**
	 * CV column.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	public function column_cv( $item ) {
		$link = $this->cv_link( (int) $item['id'] );

		return $link ? $link : '—';
	}

	/**
	 * Applied column.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	public function column_applied( $item ) {
		if ( empty( $item['created_at'] ) ) {
			return '—';
		}

		$ts = strtotime( $item['created_at'] . ' UTC' );

		return $ts ? esc_html( wp_date( vakanssi_date_format(), $ts ) ) : '—';
	}

	/**
	 * Default column renderer.
	 *
	 * @param array<string, mixed> $item   Row.
	 * @param string               $column Column key.
	 * @return string
	 */
	public function column_default( $item, $column ) {
		return isset( $item[ $column ] ) ? esc_html( (string) $item[ $column ] ) : '';
	}

	/**
	 * Friendly empty state shown when no applications match the current view.
	 *
	 * Rendered by WP_List_Table when there are zero items (fresh install or a
	 * filter that matched nothing), replacing the default "No items found." line.
	 *
	 * @return void
	 */
	public function no_items() {
		$post_job   = admin_url( 'post-new.php?post_type=' . JobPostType::POST_TYPE );
		$careers_id = (int) vakanssi_option( 'careers_page_id', 0 );
		$careers    = $careers_id > 0 ? get_permalink( $careers_id ) : '';
		?>
		<div class="vakanssi-empty" style="padding:24px 0">
			<p><strong><?php esc_html_e( 'No applications yet.', 'vakanssi' ); ?></strong></p>
			<p><?php esc_html_e( 'Share your careers page or post a job to start receiving candidates.', 'vakanssi' ); ?></p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $post_job ); ?>"><?php esc_html_e( 'Post a job', 'vakanssi' ); ?></a>
				<?php if ( $careers ) : ?>
					<a class="button" href="<?php echo esc_url( $careers ); ?>"><?php esc_html_e( 'View careers page', 'vakanssi' ); ?></a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Filter controls above the table.
	 *
	 * @param string $which Top or bottom.
	 * @return void
	 */
	protected function extra_tablenav( $which ) {
		// Filters (Job / Stage / search / export) render in the unified filter bar
		// above the table (see InboxPage::filter_bar); the tablenav keeps only bulk
		// actions + pagination. Nothing extra to render here.
		unset( $which );
	}

	/**
	 * Build the authenticated CV download link for an application (or '').
	 *
	 * @param int $application_id Application id.
	 * @return string
	 */
	private function cv_link( $application_id ) {
		$application_id = (int) $application_id;

		if ( array_key_exists( $application_id, $this->file_map ) ) {
			$file = $this->file_map[ $application_id ];
		} else {
			// Not primed (a caller outside prepare_items()) — fall back.
			$files = ( new FileRepository() )->for_application( $application_id );
			$file  = empty( $files ) ? null : $files[0];
		}

		if ( ! $file ) {
			return '';
		}

		return sprintf(
			'<a href="%s">%s</a>',
			esc_url( DownloadEndpoint::url( (int) $file['id'] ) ),
			esc_html__( 'Download CV', 'vakanssi' )
		);
	}
}
