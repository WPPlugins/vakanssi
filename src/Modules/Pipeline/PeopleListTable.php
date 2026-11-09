<?php
/**
 * People (group-by-person) list table.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Support\JobTitle;
use Vakanssi\Support\Monogram;
use WP_List_Table;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	// Canonical WP idiom for loading WP_List_Table; admin_url() returns a URL, not a filesystem path.
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * The "Group by person" view of the Applications list: one row per candidate
 * (the human), collapsing their several applications into a single row of
 * stage chips. A people directory built from the same `applications` +
 * `candidates` tables the flat list uses — no new storage.
 *
 * Grouped mode honours the SAME filter set as the flat list (job, stage,
 * candidate, search) — filter state lives in the URL, so `?job=5&group=person`
 * must never widen the result behind the recruiter's back. The filters select
 * WHICH PEOPLE are listed (anyone with at least one matching application); each
 * listed person then still shows chips for all of their visible applications,
 * which is the point of the person view.
 */
final class PeopleListTable extends WP_List_Table {

	const PER_PAGE  = 25;
	const MAX_CHIPS = 6;

	/**
	 * Stage service (for resolving chip stage names + colours).
	 *
	 * @var StageService
	 */
	private $stages;

	/**
	 * Applications for the people on the current page, keyed by candidate id.
	 *
	 * @var array<int, array<int, array<string, mixed>>>
	 */
	private $people_apps = array();

	/**
	 * Constructor.
	 *
	 * @param StageService $stages Stage service.
	 */
	public function __construct( StageService $stages ) {
		parent::__construct(
			array(
				'plural'   => 'people',
				'singular' => 'person',
				'ajax'     => false,
			)
		);
		$this->stages = $stages;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_columns() {
		return array(
			'candidate'    => __( 'Candidate', 'vakanssi' ),
			'applications' => __( 'Applications', 'vakanssi' ),
			'updated'      => __( 'Last activity', 'vakanssi' ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_sortable_columns() {
		return array(
			'candidate' => array( 'last_name', false ),
			'updated'   => array( 'last_activity', true ),
		);
	}

	/**
	 * No per-person bulk actions (bulk stage moves/deletes are per application,
	 * available on the flat list).
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions() {
		return array();
	}

	/**
	 * Empty state.
	 *
	 * @return void
	 */
	public function no_items() {
		esc_html_e( 'No people match these filters yet.', 'vakanssi' );
	}

	/**
	 * Query one row per candidate, then their applications for the chips.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'candidate' );

		$per_page = self::PER_PAGE;
		$page     = max( 1, $this->get_pagenum() );
		$offset   = ( $page - 1 ) * $per_page;

		list( $total, $this->items ) = $this->query_page( $per_page, $offset );

		$this->load_people_apps( wp_list_pluck( $this->items, 'id' ) );

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);
	}

	/**
	 * One page of people (one row per candidate with an application matching
	 * the request's filters, search and sort), and how many there are in all.
	 *
	 * The full filter set, identical to the applications list: dropping
	 * job/stage/candidate here meant `?job=5&group=person` listed every
	 * candidate in the database while the URL still said job=5. The predicates
	 * are the ones {@see ApplicationsQuery} documents, each always present and
	 * switched off by its own value. Only real people are listed: an
	 * email-less application is not a "person" row.
	 *
	 * @param int $per_page Rows per page.
	 * @param int $offset   Rows to skip.
	 * @return array{0: int, 1: array<int, array<string, mixed>>}
	 */
	private function query_page( $per_page, $offset ) {
		global $wpdb;

		$apps       = vakanssi_table( 'applications' );
		$candidates = vakanssi_table( 'candidates' );
		$args       = $this->filter_args();

		$f = ApplicationsQuery::filters( $args );

		list( $column, $ascending ) = $this->sort();

		// Three shapes, so each keeps the plan its clause-by-clause statement
		// had. A statement that names a.job_id or a.stage_id cannot count off
		// the candidate_id index even when those predicates fold away, and
		// with no application filter that index scan is the cheapest count
		// (EXPLAIN on a 30,000-application site: index scan before, table scan
		// with the full predicate set).
		if ( ! $f['job'] && ! $f['candidate'] && ! $f['stage'] && '' === $f['search'] ) {
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT a.candidate_id) FROM %i a LEFT JOIN %i c ON c.id = a.candidate_id WHERE a.candidate_id > 0', $apps, $candidates ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications and vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
		} elseif ( ! $f['job'] && ! $f['candidate'] && ! $f['stage'] ) {
			$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications and vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT a.candidate_id) FROM %i a LEFT JOIN %i c ON c.id = a.candidate_id
					WHERE a.candidate_id > 0
						AND ( %s = '' OR c.email LIKE %s
							OR ( %d = 0 AND ( c.first_name LIKE %s OR c.last_name LIKE %s ) )
							OR ( %d = 1 AND ( CONCAT_WS(' ', c.first_name, c.last_name) LIKE %s OR CONCAT_WS(' ', c.last_name, c.first_name) LIKE %s ) ) )",
					array( $apps, $candidates, $f['search'], $f['like'], $f['spaced'], $f['like'], $f['like'], $f['spaced'], $f['like'], $f['like'] )
				)
			);
		} else {
			$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications and vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT a.candidate_id) FROM %i a LEFT JOIN %i c ON c.id = a.candidate_id
					WHERE a.candidate_id > 0
						AND ( %d = 0 OR a.job_id = %d )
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
			$items = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications and vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare(
					"SELECT c.id, c.first_name, c.last_name, c.email, COUNT(a.id) AS app_count, MAX(a.created_at) AS last_activity, MIN(a.created_at) AS first_applied FROM %i a LEFT JOIN %i c ON c.id = a.candidate_id
					WHERE a.candidate_id > 0
						AND ( %d = 0 OR a.job_id = %d )
						AND ( %d = 0 OR a.candidate_id = %d )
						AND ( %d = 0 OR a.stage_id = %d )
						AND ( %s = '' OR c.email LIKE %s
							OR ( %d = 0 AND ( c.first_name LIKE %s OR c.last_name LIKE %s ) )
							OR ( %d = 1 AND ( CONCAT_WS(' ', c.first_name, c.last_name) LIKE %s OR CONCAT_WS(' ', c.last_name, c.first_name) LIKE %s ) ) )
					GROUP BY c.id, c.first_name, c.last_name, c.email
					ORDER BY %i ASC, c.id DESC LIMIT %d OFFSET %d",
					array( $apps, $candidates, $f['job'], $f['job'], $f['candidate'], $f['candidate'], $f['stage'], $f['stage'], $f['search'], $f['like'], $f['spaced'], $f['like'], $f['like'], $f['spaced'], $f['like'], $f['like'], $column, $per_page, $offset )
				),
				ARRAY_A
			);
		} else {
			$items = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_applications and vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare(
					"SELECT c.id, c.first_name, c.last_name, c.email, COUNT(a.id) AS app_count, MAX(a.created_at) AS last_activity, MIN(a.created_at) AS first_applied FROM %i a LEFT JOIN %i c ON c.id = a.candidate_id
					WHERE a.candidate_id > 0
						AND ( %d = 0 OR a.job_id = %d )
						AND ( %d = 0 OR a.candidate_id = %d )
						AND ( %d = 0 OR a.stage_id = %d )
						AND ( %s = '' OR c.email LIKE %s
							OR ( %d = 0 AND ( c.first_name LIKE %s OR c.last_name LIKE %s ) )
							OR ( %d = 1 AND ( CONCAT_WS(' ', c.first_name, c.last_name) LIKE %s OR CONCAT_WS(' ', c.last_name, c.first_name) LIKE %s ) ) )
					GROUP BY c.id, c.first_name, c.last_name, c.email
					ORDER BY %i DESC, c.id DESC LIMIT %d OFFSET %d",
					array( $apps, $candidates, $f['job'], $f['job'], $f['candidate'], $f['candidate'], $f['stage'], $f['stage'], $f['search'], $f['like'], $f['spaced'], $f['like'], $f['like'], $f['spaced'], $f['like'], $f['like'], $column, $per_page, $offset )
				),
				ARRAY_A
			);
		}

		return array( $total, $items );
	}

	/**
	 * The request's filters, in the shape {@see ApplicationsQuery::filters()}
	 * reads.
	 *
	 * @return array<string, mixed>
	 */
	private function filter_args() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$search    = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';
		$job       = isset( $_GET['job'] ) ? absint( wp_unslash( $_GET['job'] ) ) : 0;
		$stage     = isset( $_GET['stage'] ) ? absint( wp_unslash( $_GET['stage'] ) ) : 0;
		$candidate = isset( $_GET['candidate'] ) ? absint( wp_unslash( $_GET['candidate'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return array(
			'job'       => $job,
			'stage'     => $stage,
			'candidate' => $candidate,
			'search'    => $search,
		);
	}

	/**
	 * Load the (authorization-scoped) applications for a set of candidates, newest
	 * first, grouped by candidate id — the source of each person's stage chips.
	 *
	 * @param array<int, mixed> $candidate_ids Candidate ids on the current page.
	 * @return void
	 */
	private function load_people_apps( array $candidate_ids ) {
		$ids = array_values( array_filter( array_map( 'absint', $candidate_ids ) ) );
		if ( empty( $ids ) ) {
			return;
		}

		$rows = $this->people_app_rows( $ids );

		$job_ids = array();
		foreach ( $rows as $row ) {
			$this->people_apps[ (int) $row['candidate_id'] ][] = $row;
			$job_ids[ (int) $row['job_id'] ]                   = true;
		}

		// Resolve every pipeline this page's chips will need in one query.
		// column_applications() asks for a job's stage map per chip; that is a
		// cache hit inside StageService, but only for a job already resolved,
		// and the first resolution of each job cost a query (two, before the
		// template fallback was cached). Twenty-five people with six chips each
		// on distinct jobs measured 303 queries for one page.
		$this->stages->prime_jobs( array_keys( $job_ids ) );
	}

	/**
	 * The applications behind a page of people, newest first. No job or stage
	 * filter: the chips show the whole person.
	 *
	 * @param array<int, int> $ids Candidate ids on the current page.
	 * @return array<int, array<string, mixed>>
	 */
	private function people_app_rows( array $ids ) {
		global $wpdb;

		$apps = vakanssi_table( 'applications' );

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				'SELECT a.id, a.candidate_id, a.job_id, a.job_title, a.stage_id, a.status FROM %i a WHERE a.candidate_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY a.created_at DESC, a.id DESC',
				array_merge( array( $apps ), $ids )
			),
			ARRAY_A
		);
	}

	/**
	 * The request's sort, from an allowlist, and whether it ascends. The
	 * column is bound with %i: `last_name` resolves to the selected
	 * `c.last_name`, and `last_activity` is the SELECT's own alias. Only the
	 * direction picks between two statements.
	 *
	 * @return array{0: string, 1: bool}
	 */
	private function sort() {
		$columns = array( 'last_name', 'last_activity' );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only sort.
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'last_activity';
		$orderby = in_array( $orderby, $columns, true ) ? $orderby : 'last_activity';
		$order   = ( isset( $_GET['order'] ) && 'asc' === strtolower( sanitize_key( wp_unslash( $_GET['order'] ) ) ) ) ? 'ASC' : 'DESC';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return array( $orderby, 'ASC' === $order );
	}

	/**
	 * Candidate column: monogram + name (links to their applications) + email +
	 * application count.
	 *
	 * @param array<string, mixed> $item Person row.
	 * @return string
	 */
	public function column_candidate( $item ) {
		$name = trim( $item['first_name'] . ' ' . $item['last_name'] );
		// Initials from the stored name, not the placeholder, as everywhere
		// else (CandidatesListTable::column_candidate()).
		$mono = Monogram::for_candidate( (int) $item['id'], $name );
		if ( '' === $name ) {
			$name = __( '(no name)', 'vakanssi' );
		}

		$mono_html = sprintf(
			'<span class="vakanssi-monogram" aria-hidden="true" style="background:%1$s;color:%2$s;">%3$s</span>',
			esc_attr( $mono['bg'] ),
			esc_attr( $mono['fg'] ),
			esc_html( $mono['initials'] )
		);

		// Name drills into the flat list scoped to this person's applications.
		$url   = add_query_arg(
			array(
				'page'      => InboxPage::SLUG,
				'view'      => 'list',
				'candidate' => (int) $item['id'],
			),
			admin_url( 'admin.php' )
		);
		$count = (int) $item['app_count'];
		$text  = sprintf( '<a href="%s"><strong>%s</strong></a>', esc_url( $url ), esc_html( $name ) );
		if ( ! empty( $item['email'] ) ) {
			$text .= sprintf( '<br /><a href="%1$s">%2$s</a>', esc_url( 'mailto:' . $item['email'] ), esc_html( $item['email'] ) );
		}
		$text .= '<div class="vakanssi-person-count">' . esc_html(
			sprintf(
				/* translators: %d: number of applications by this person. */
				_n( '%d application', '%d applications', $count, 'vakanssi' ),
				$count
			)
		) . '</div>';

		return '<div class="vakanssi-cand-cell">' . $mono_html . '<div class="vakanssi-cand-text">' . $text . '</div></div>';
	}

	/**
	 * Applications column: a stage chip per application, each opening its drawer.
	 *
	 * @param array<string, mixed> $item Person row.
	 * @return string
	 */
	public function column_applications( $item ) {
		$apps = isset( $this->people_apps[ (int) $item['id'] ] ) ? $this->people_apps[ (int) $item['id'] ] : array();
		if ( empty( $apps ) ) {
			return '&mdash;';
		}

		$chips = '';
		$shown = 0;
		foreach ( $apps as $app ) {
			if ( $shown >= self::MAX_CHIPS ) {
				break;
			}
			$map        = $this->stages->map_for_job( (int) $app['job_id'] );
			$stage      = isset( $map[ (int) $app['stage_id'] ] ) ? $map[ (int) $app['stage_id'] ] : null;
			$stage_name = $stage ? (string) $stage['name'] : __( 'New', 'vakanssi' );
			$color      = $stage ? (string) $stage['color'] : '#29524c';
			$title      = JobTitle::for_job( $app['job_title'], $app['job_id'] );

			$url    = add_query_arg(
				array(
					'page' => InboxPage::SLUG,
					'view' => 'board',
					'open' => (int) $app['id'],
				),
				admin_url( 'admin.php' )
			);
			$chips .= sprintf(
				'<a href="%1$s" class="vakanssi-appchip" style="border-inline-start-color:%2$s;border-left-color:%2$s;"><span class="vakanssi-appchip-job">%3$s</span><span class="vakanssi-appchip-stage">%4$s</span></a>',
				esc_url( $url ),
				esc_attr( $color ),
				esc_html( $title ),
				esc_html( $stage_name )
			);
			++$shown;
		}

		$more = count( $apps ) - $shown;
		if ( $more > 0 ) {
			$chips .= sprintf(
				'<span class="vakanssi-appchip-more">%s</span>',
				esc_html(
					sprintf(
						/* translators: %d: number of further applications not shown. */
						_nx( '+%d more', '+%d more', $more, 'further applications', 'vakanssi' ),
						$more
					)
				)
			);
		}

		return '<div class="vakanssi-appchips">' . $chips . '</div>';
	}

	/**
	 * Last-activity column.
	 *
	 * @param array<string, mixed> $item Person row.
	 * @return string
	 */
	public function column_updated( $item ) {
		return $item['last_activity']
			? esc_html( wp_date( vakanssi_date_format(), strtotime( $item['last_activity'] . ' UTC' ) ) )
			: '&mdash;';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $item   Row.
	 * @param string               $column Column id.
	 * @return string
	 */
	protected function column_default( $item, $column ) {
		return '';
	}
}
