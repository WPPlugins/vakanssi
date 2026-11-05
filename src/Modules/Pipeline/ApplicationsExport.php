<?php
/**
 * Applications CSV export.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Security\Capabilities;
use Vakanssi\Support\Csv;
use Vakanssi\Support\CsvDownload;
use Vakanssi\Support\JobTitle;
use Vakanssi\Support\PlainText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Streams the (filtered) applications inbox as CSV via admin-post.
 *
 * Transport is the shared {@see CsvDownload::stream()} (EXPORT_DATA cap + nonce + streamed fputcsv).
 * Queries with the shared {@see ApplicationsQuery} filters so its filters
 * match the List view exactly. Every candidate-controlled cell goes through
 * {@see Csv::escape_row()}: spreadsheet formula injection is a real attack
 * vector here.
 */
final class ApplicationsExport {

	const ACTION = 'vakanssi_applications_export';

	/**
	 * Default ceiling on exported rows.
	 *
	 * A safety net from before the fetch was chunked, and it used to be a
	 * SILENT one: the generator simply stopped at 50,000 and emitted an
	 * ordinary last row, so an organisation with more applications downloaded a
	 * file that looked complete and was not — the worst possible outcome for
	 * the compliance, migration and audit work these exports exist for.
	 *
	 * Two things changed. The file now ends with an explicit truncation row
	 * when the cap is reached, so no one can mistake a partial export for a
	 * whole one. And the ceiling is filterable, so a site that needs everything
	 * can have it: fetching is chunked and memory-bounded (see
	 * {@see CsvDownload::chunk_size()}), and the rows stream straight out, so
	 * the cap protects execution time rather than memory.
	 */
	const MAX_ROWS = 50000;

	/**
	 * The effective row ceiling for this export.
	 *
	 * @return int Maximum data rows; 0 or less means no ceiling.
	 */
	public static function max_rows() {
		/**
		 * Filters the maximum number of rows in an applications CSV export.
		 *
		 * Return 0 (or a negative number) to export every matching row.
		 *
		 * @param int $max_rows Default {@see MAX_ROWS}.
		 */
		return (int) apply_filters( 'vakanssi/export/applications_max_rows', self::MAX_ROWS );
	}

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Build the nonce'd export URL carrying the current list filters.
	 *
	 * @return string
	 */
	public static function url() {
		$args = array( 'action' => self::ACTION );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filter passthrough; the handler re-checks its own nonce.
		// `candidate` is the person filter behind the drawer's "See all N
		// applications": the screen applies it, so the export must too.
		foreach ( array( 'job', 'stage', 's', 'candidate' ) as $key ) {
			if ( isset( $_GET[ $key ] ) && '' !== $_GET[ $key ] ) {
				// add_query_arg() does not encode values itself — pre-encode so
				// reserved characters (e.g. "&" in a "R&D" search) survive intact
				// instead of truncating the query string at the handler.
				$args[ $key ] = rawurlencode( sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), self::ACTION );
	}

	/**
	 * The filters of the current export request: job, stage, search and
	 * candidate, the same four {@see url()} carries from the list screen.
	 *
	 * Verifies the export nonce itself, so the `$_GET` reads below sit behind
	 * their own check (and the handler's flow is: capability, then this).
	 * Each value is unslashed and sanitized here.
	 *
	 * @return array{job: int, stage: int, search: string, candidate: int}
	 */
	public function request_filters() {
		check_admin_referer( self::ACTION );

		return array(
			'job'       => isset( $_GET['job'] ) ? absint( wp_unslash( $_GET['job'] ) ) : 0,
			'stage'     => isset( $_GET['stage'] ) ? absint( wp_unslash( $_GET['stage'] ) ) : 0,
			'search'    => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
			'candidate' => isset( $_GET['candidate'] ) ? absint( wp_unslash( $_GET['candidate'] ) ) : 0,
		);
	}

	/**
	 * The export dataset as an array: one header row + escaped data rows.
	 *
	 * Convenience wrapper over {@see stream_rows()} for callers (and tests) that
	 * want the whole thing in memory at small sizes. The download handler does
	 * NOT use this — see the generator below for why.
	 *
	 * @param array<string, mixed> $args Filter args for {@see ApplicationsQuery::filters()}.
	 * @return array<int, array<int, string>>
	 */
	public function rows( array $args ) {
		return iterator_to_array( $this->stream_rows( $args ), false );
	}

	/**
	 * The export dataset, yielded one escaped row at a time.
	 *
	 * Rows are fetched in bounded chunks (see {@see CsvDownload::chunk_size()})
	 * so peak memory tracks the chunk, not the export. This used to be a single
	 * `LIMIT 50000` select whose result set was materialised twice — once as
	 * `$results`, once as the built `$rows` — before the transport saw a byte:
	 * 126.5 MB peak at the cap, which is a fatal OOM on a `memory_limit = 128M`
	 * shared host, producing no file and no error the user can act on.
	 *
	 * Side-effect-free so tests exercise the full pipeline without the
	 * stream/exit transport below.
	 *
	 * @param array<string, mixed> $args Filter args for {@see ApplicationsQuery::filters()}.
	 * @return \Generator<int, array<int, string>>
	 */
	public function stream_rows( array $args ) {
		$header = array( 'id', 'applied_at_utc', 'first_name', 'last_name', 'email', 'phone', 'job_title', 'stage', 'status', 'source', 'has_cv', 'rating' );

		/**
		 * Filters the applications CSV export's header row.
		 *
		 * A callback appending a column here must also append the matching value
		 * to every data row via {@see 'vakanssi/export/row'} (same position),
		 * or the file's columns and values drift out of alignment; removing a
		 * built-in column here is the callback's own responsibility to keep
		 * consistent with the row filter too.
		 *
		 * @since 0.32.0
		 *
		 * @param string[] $header Column names, in order.
		 * @param string   $kind   Always `'applications'` for this export.
		 */
		// Each cell checked where it returns, as a printed filter's value is
		// (FilteredString::each()): a broken one keeps the built-in name.
		$header = \Vakanssi\Support\FilteredString::each( 'vakanssi/export/columns', apply_filters( 'vakanssi/export/columns', $header, 'applications' ), $header );

		// A filter-added column name can itself be attacker-influenceable, so it
		// goes through the same formula-injection guard every data cell does —
		// escape_cell() is a no-op on every built-in header name (none start
		// with =/+/-/@), so this changes nothing for the default column set.
		yield Csv::escape_row( $header );

		// `id DESC` breaks any `created_at` tie, so the ordering is total and
		// OFFSET paging can neither skip nor repeat a row.
		$chunk    = CsvDownload::chunk_size();
		$offset   = 0;
		$max_rows = self::max_rows();
		$capped   = $max_rows > 0;

		while ( ! $capped || $offset < $max_rows ) {
			$limit = $capped ? min( $chunk, $max_rows - $offset ) : $chunk;

			$results = $this->fetch( $args, $limit, $offset );

			if ( ! $results ) {
				break;
			}

			foreach ( $results as $r ) {
				// get_the_title() text either way (`&#8217;` for an
				// apostrophe), which a spreadsheet shows literally.
				$job_title = PlainText::from_html( JobTitle::for_job( $r['job_title'], $r['job_id'] ) );

				$row = array(
					$r['id'],
					$r['created_at'],
					// Names and stage are stored through sanitize_text_field(), which
					// writes a `<` as `&lt;`; a spreadsheet shows that literally.
					PlainText::from_html( $r['first_name'] ),
					PlainText::from_html( $r['last_name'] ),
					(string) $r['email'],
					(string) $r['phone'],
					(string) $job_title,
					PlainText::from_html( $r['stage'] ),
					(string) $r['status'],
					PlainText::from_html( $r['source'] ),
					$r['has_cv'] ? 'yes' : 'no',
					(string) (int) $r['rating'],
				);

				/**
				 * Filters one applications CSV export data row, BEFORE CSV
				 * escaping (formula-injection guarding) is applied — a
				 * filter-added value goes through {@see Csv::escape_row()}
				 * exactly like a built-in one.
				 *
				 * @since 0.32.0
				 *
				 * @param array<int, string> $row  Row cells, in the same order as
				 *                                  the (possibly filtered) header.
				 * @param array<string, mixed> $item The raw source database row for
				 *                                    this application, so a callback
				 *                                    can derive an added column's value.
				 * @param string              $kind Always `'applications'` for this export.
				 */
				// Each cell checked as the header's are: a broken one keeps its value.
				$row = \Vakanssi\Support\FilteredString::each( 'vakanssi/export/row', apply_filters( 'vakanssi/export/row', $row, $r, 'applications' ), $row );

				yield Csv::escape_row( $row );
			}

			$fetched = count( $results );
			unset( $results );

			if ( $fetched < $limit ) {
				return;
			}

			$offset += $fetched;
		}

		// The loop ended on the cap rather than on running out of rows. Only say
		// so if something really was left behind: a result set that is exactly
		// the size of the cap is complete, and crying truncation on it would
		// send people hunting for records that do not exist. One bounded probe
		// answers it, and only ever runs on a capped export.
		if ( array() !== $this->fetch( $args, 1, $max_rows ) ) {
			// A truncated export that ends on an ordinary data row is
			// indistinguishable from a complete one, and that is exactly how an
			// incomplete compliance or migration extract goes unnoticed.
			yield Csv::escape_row( array( self::truncation_notice( $max_rows ) ) );
		}
	}

	/**
	 * One chunk of export rows, newest first.
	 *
	 * `rating` is a column on the core applications table and the Candidates
	 * screen both shows and sorts by it, so it is exported unconditionally. It
	 * used to be gated on another module being active, which meant a user
	 * rated candidates, sorted the list by those ratings, exported, and got a
	 * file with the column silently missing.
	 *
	 * The filter predicates are the ones {@see ApplicationsQuery} documents,
	 * each always present and switched off by its own value. `id DESC` breaks
	 * any `created_at` tie, so the ordering is total and OFFSET paging can
	 * neither skip nor repeat a row.
	 *
	 * @param array<string, mixed> $args   Filter args for {@see ApplicationsQuery::filters()}.
	 * @param int                  $limit  Rows to fetch.
	 * @param int                  $offset Rows to skip.
	 * @return array<int, array<string, mixed>>
	 */
	private function fetch( array $args, $limit, $offset ) {
		global $wpdb;

		$apps       = vakanssi_table( 'applications' );
		$candidates = vakanssi_table( 'candidates' );
		$stages     = vakanssi_table( 'stages' );
		$files      = vakanssi_table( 'files' );

		$f = ApplicationsQuery::filters( $args );

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_files, vakanssi_applications, vakanssi_candidates and vakanssi_stages; no WordPress API reads or writes plugin tables, and this result is not cached because an export must read live rows.
			$wpdb->prepare(
				"SELECT a.id, a.created_at, c.first_name, c.last_name, c.email, c.phone, a.job_title, a.job_id, s.name AS stage, a.status, a.source, EXISTS(SELECT 1 FROM %i f WHERE f.application_id = a.id) AS has_cv, a.rating FROM %i a LEFT JOIN %i c ON a.candidate_id = c.id LEFT JOIN %i s ON a.stage_id = s.id
				WHERE ( %d = 0 OR a.job_id = %d )
					AND ( %d = 0 OR a.candidate_id = %d )
					AND ( %d = 0 OR a.stage_id = %d )
					AND ( %s = '' OR c.email LIKE %s
						OR ( %d = 0 AND ( c.first_name LIKE %s OR c.last_name LIKE %s ) )
						OR ( %d = 1 AND ( CONCAT_WS(' ', c.first_name, c.last_name) LIKE %s OR CONCAT_WS(' ', c.last_name, c.first_name) LIKE %s ) ) )
				ORDER BY a.created_at DESC, a.id DESC LIMIT %d OFFSET %d",
				array( $files, $apps, $candidates, $stages, $f['job'], $f['job'], $f['candidate'], $f['candidate'], $f['stage'], $f['stage'], $f['search'], $f['like'], $f['spaced'], $f['like'], $f['like'], $f['spaced'], $f['like'], $f['like'], (int) $limit, (int) $offset )
			),
			ARRAY_A
		);
	}

	/**
	 * The trailing marker written when an export hit its row ceiling.
	 *
	 * @param int $max_rows Ceiling that was reached.
	 * @return string
	 */
	public static function truncation_notice( $max_rows ) {
		return sprintf(
			/* translators: %s: number of exported rows, e.g. "50,000". */
			__( 'TRUNCATED: this export stopped at %s rows and does not contain every matching record. Narrow the filters and export again, or raise the limit.', 'vakanssi' ),
			number_format_i18n( (int) $max_rows )
		);
	}

	/**
	 * Stream the CSV download (admin-post handler).
	 *
	 * @return void
	 */
	public function handle() {
		if ( ! current_user_can( Capabilities::EXPORT_DATA ) ) {
			// 403, not the default 500: this is an authenticated user who lacks a
			// capability, not a server fault. A 500 here made ordinary permission
			// denials indistinguishable from real errors in access logs and
			// error-rate alerting.
			wp_die( esc_html__( 'You do not have permission.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}
		$args = $this->request_filters();

		CsvDownload::stream( 'vakanssi-applications-' . gmdate( 'Ymd-His' ) . '.csv', $this->stream_rows( $args ) );
	}
}
