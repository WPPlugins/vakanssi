<?php
/**
 * Jobs admin list columns.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Modules\Pipeline\InboxPage;

use Vakanssi\Database\Repositories\ApplicationRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Replaces the recruiter-meaningless Author column on the Jobs list with an
 * Applications count that links to that job's filtered candidate list, and
 * flags jobs whose (published) title collides with another job's — a common
 * source of duplicate postings.
 */
class JobsAdminColumns {

	/**
	 * How many days before the closing date a job reads as "Closing soon".
	 */
	const SOON_DAYS = 14;

	/**
	 * Post titles shared by more than one published job, keyed and valued by
	 * the title itself for O(1) lookup. Null until first computed; computed at
	 * most once per request regardless of how many rows are rendered.
	 *
	 * @var array<string, string>|null
	 */
	private $duplicate_titles;

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'manage_' . JobPostType::POST_TYPE . '_posts_columns', array( $this, 'columns' ) );
		add_action( 'manage_' . JobPostType::POST_TYPE . '_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( $this, 'filter_dropdown' ) );
		add_action( 'pre_get_posts', array( $this, 'filter_query' ) );
	}

	/**
	 * Classify a job by its closing date: `open`, `soon`, or `expired`.
	 *
	 * A job with no closing date is always `open`. `expired` mirrors
	 * {@see JobEligibility::is_expired()} exactly (end-of-day, site timezone).
	 *
	 * @param string $valid_through Y-m-d closing date, or ''.
	 * @return string
	 */
	public static function availability( $valid_through ) {
		$valid_through = trim( (string) $valid_through );
		if ( '' === $valid_through ) {
			return 'open';
		}
		if ( JobEligibility::is_expired( $valid_through ) ) {
			return 'expired';
		}

		$ts = JobFields::closing_timestamp( $valid_through );
		if ( $ts && $ts <= time() + self::SOON_DAYS * DAY_IN_SECONDS ) {
			return 'soon';
		}

		return 'open';
	}

	/**
	 * Swap the Author column for an Applications column, placed immediately
	 * before the Date column.
	 *
	 * WordPress core calls `manage_{post_type}_posts_columns` exactly once per
	 * list-table render, before any `manage_{post_type}_posts_custom_column`
	 * calls for that page — so resetting the duplicate-title cache here keeps
	 * it scoped to a single request/page load without a dedicated hook.
	 *
	 * @param array<string, string> $columns Existing column headers.
	 * @return array<string, string>
	 */
	public function columns( $columns ) {
		$this->duplicate_titles = null;

		unset( $columns['author'] );

		$with_applications = array();
		$inserted          = false;

		foreach ( $columns as $key => $label ) {
			if ( 'date' === $key ) {
				$with_applications['vakanssi_status']       = esc_html__( 'Status', 'vakanssi' );
				$with_applications['vakanssi_applications'] = esc_html__( 'Applications', 'vakanssi' );
				$inserted                                   = true;
			}
			$with_applications[ $key ] = $label;
		}

		if ( ! $inserted ) {
			$with_applications['vakanssi_status']       = esc_html__( 'Status', 'vakanssi' );
			$with_applications['vakanssi_applications'] = esc_html__( 'Applications', 'vakanssi' );
		}

		return $with_applications;
	}

	/**
	 * Render the Applications column cell.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Job post id.
	 * @return void
	 */
	public function render_column( $column, $post_id ) {
		if ( 'vakanssi_status' === $column ) {
			$this->render_status( $post_id );
			return;
		}

		if ( 'vakanssi_applications' !== $column ) {
			return;
		}

		$count = ( new ApplicationRepository() )->count_for_job( $post_id );

		// The count itself still means something with Applications switched off
		// (the rows are there), but the screen it links to is not registered,
		// so linking would land the user on "Sorry, you are not allowed to
		// access this page". Guarded rather than declared: Jobs works perfectly
		// well without Pipeline, and pipeline already declares jobs, so
		// declaring the reverse edge would be a cycle that disables both.
		if ( $count > 0 && vakanssi_module_active( 'pipeline' ) ) {
			$link = add_query_arg(
				array(
					'page' => InboxPage::SLUG,
					'view' => 'list',
					'job'  => $post_id,
				),
				admin_url( 'admin.php' )
			);

			printf(
				'<a href="%1$s">%2$s</a>',
				esc_url( $link ),
				esc_html( number_format_i18n( $count ) )
			);
		} else {
			// Never hide a count: an unlinked number when there is nowhere to
			// send the user, not a zero.
			echo '<span class="description">' . esc_html( number_format_i18n( $count ) ) . '</span>';
		}

		if ( $this->has_duplicate_title( $post_id ) ) {
			echo ' <span class="description">' . esc_html__( '(duplicate title)', 'vakanssi' ) . '</span>';
		}
	}

	/**
	 * Render the Status cell — Open / Closing soon / Expired — from the closing
	 * date. Coloured inline because the plugin's admin stylesheet is not loaded
	 * on the core edit.php list screen.
	 *
	 * @param int $post_id Job post id.
	 * @return void
	 */
	private function render_status( $post_id ) {
		$status = self::availability( (string) get_post_meta( $post_id, JobFields::META_VALID_THROUGH, true ) );

		$map                   = array(
			'expired' => array( __( 'Expired', 'vakanssi' ), '#b32d2e' ),
			'soon'    => array( __( 'Closing soon', 'vakanssi' ), '#8a6d1b' ),
			'open'    => array( __( 'Open', 'vakanssi' ), '#1a7f37' ),
		);
		list( $label, $color ) = $map[ $status ];

		printf(
			'<span style="color:%1$s;font-weight:600">%2$s</span>',
			esc_attr( $color ),
			esc_html( $label )
		);
	}

	/**
	 * Add an Open / Expired filter to the Jobs list toolbar.
	 *
	 * @param string $post_type Current list post type.
	 * @return void
	 */
	public function filter_dropdown( $post_type ) {
		if ( JobPostType::POST_TYPE !== $post_type ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter.
		$current = isset( $_GET['vakanssi_availability'] ) ? sanitize_key( wp_unslash( $_GET['vakanssi_availability'] ) ) : '';
		$options = array(
			''        => __( 'All statuses', 'vakanssi' ),
			'open'    => __( 'Open', 'vakanssi' ),
			'expired' => __( 'Expired', 'vakanssi' ),
		);

		echo '<select name="vakanssi_availability">';
		foreach ( $options as $value => $label ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $current, $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
	}

	/**
	 * Apply the Open / Expired filter to the main Jobs list query.
	 *
	 * @param \WP_Query $query Query.
	 * @return void
	 */
	public function filter_query( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() || JobPostType::POST_TYPE !== $query->get( 'post_type' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter.
		$filter = isset( $_GET['vakanssi_availability'] ) ? sanitize_key( wp_unslash( $_GET['vakanssi_availability'] ) ) : '';
		if ( 'open' !== $filter && 'expired' !== $filter ) {
			return;
		}

		$today = current_datetime()->format( 'Y-m-d' );
		$key   = JobFields::META_VALID_THROUGH;

		if ( 'expired' === $filter ) {
			// A closing date strictly before today (site timezone).
			$meta = array(
				'relation' => 'AND',
				array(
					'key'     => $key,
					'value'   => '',
					'compare' => '!=',
				),
				array(
					'key'     => $key,
					'value'   => $today,
					'compare' => '<',
					'type'    => 'DATE',
				),
			);
		} else {
			// No closing date, or one today or later.
			$meta = array(
				'relation' => 'OR',
				array(
					'key'     => $key,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => $key,
					'value'   => '',
					'compare' => '=',
				),
				array(
					'key'     => $key,
					'value'   => $today,
					'compare' => '>=',
					'type'    => 'DATE',
				),
			);
		}

		$query->set( 'meta_query', $meta ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin list filter on a single job screen.
	}

	/**
	 * Whether this post's exact title is shared by another published job.
	 *
	 * @param int $post_id Job post id.
	 * @return bool
	 */
	private function has_duplicate_title( $post_id ) {
		$title = get_the_title( $post_id );

		if ( '' === $title ) {
			return false;
		}

		return isset( $this->duplicate_titles()[ $title ] );
	}

	/**
	 * Titles shared by more than one published job, computed once per request
	 * via a single grouped query rather than per row.
	 *
	 * @return array<string, string>
	 */
	private function duplicate_titles() {
		if ( null === $this->duplicate_titles ) {
			global $wpdb;

			$titles = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one grouped read of the published job titles that occur more than once in wp_posts; no WordPress API returns duplicate titles, and the result is kept in $this->duplicate_titles for the rest of the request.
				$wpdb->prepare(
					'SELECT post_title FROM %i WHERE post_type = %s AND post_status = %s GROUP BY post_title HAVING COUNT(*) > 1',
					array( $wpdb->posts, JobPostType::POST_TYPE, 'publish' )
				)
			);

			$this->duplicate_titles = array_combine( $titles, $titles );
		}

		return $this->duplicate_titles;
	}
}
