<?php
/**
 * Expired-job search visibility.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps closed jobs out of search — on every SEO-plugin configuration.
 *
 * "This job is closed" is one fact with several audiences, and expressing it to
 * only one of them is how expired listings stayed indexable. Core and Yoast read
 * `wp_robots`, but Rank Math (`remove_all_filters( 'wp_robots' )` on `wp`) and
 * All in One SEO (the same call on `wp_head` priority -1) both discard that
 * filter wholesale and print their own directives, so a `wp_robots` callback
 * alone is silently dropped on a large share of real installs.
 *
 * The sitemaps are the second audience: a URL that is `noindex` in HTML but
 * still listed in a sitemap is what Search Console reports as "Submitted URL
 * marked noindex", and every sitemap generator here — core's included — needs
 * telling separately.
 *
 * So the expiry predicate lives here once and fans out to all of them. Adding a
 * new SEO plugin means adding its two hooks below, not rediscovering the rule.
 */
class SearchVisibility {

	/**
	 * Field reader.
	 *
	 * @var JobFields
	 */
	private $fields;

	/**
	 * Memoised expired-job ids for this request (sitemap paths only).
	 *
	 * @var array<int, int>|null
	 */
	private $expired_ids = null;

	/**
	 * Constructor.
	 *
	 * @param JobFields $fields Field reader.
	 */
	public function __construct( JobFields $fields ) {
		$this->fields = $fields;
	}

	/**
	 * Hook registration — one predicate, every audience.
	 *
	 * @return void
	 */
	public function register() {
		// Robots directives: core + Yoast merge `wp_robots`; Rank Math and
		// AIOSEO throw it away and expose their own array instead.
		add_filter( 'wp_robots', array( $this, 'robots' ) );
		add_filter( 'rank_math/frontend/robots', array( $this, 'vendor_robots' ) );
		add_filter( 'aioseo_robots_meta', array( $this, 'vendor_robots' ) );

		// Sitemaps: core takes query args, the others filter their entries.
		add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'sitemap_query_args' ), 10, 2 );
		add_filter( 'wpseo_exclude_from_sitemap_by_post_ids', array( $this, 'excluded_sitemap_ids' ) );
		add_filter( 'rank_math/sitemap/entry', array( $this, 'rank_math_sitemap_entry' ), 10, 3 );
		add_filter( 'aioseo_sitemap_posts', array( $this, 'aioseo_sitemap_entries' ), 10, 2 );
	}

	/* --- robots ----------------------------------------------------------- */

	/**
	 * Core/Yoast robots: mark expired and sample job pages noindex.
	 *
	 * Note: noindex only — not nofollow; the page's internal links (other open
	 * roles, the careers page) stay useful to a crawler.
	 *
	 * @param array<string, mixed> $robots Robots directives.
	 * @return array<string, mixed>
	 */
	public function robots( $robots ) {
		if ( is_array( $robots ) && ( $this->is_expired_singular_job() || $this->is_sample_singular_job() ) ) {
			$robots['noindex'] = true;
		}

		return $robots;
	}

	/**
	 * Rank Math / AIOSEO robots: same directive, different array convention.
	 *
	 * Both build a keyed map of literal directives (`[ 'index' => 'index' ]`),
	 * not booleans, and join the values with commas. Setting `noindex` without
	 * removing `index` would therefore print the self-contradictory
	 * `index, follow, noindex`, so the positive directive is dropped first.
	 *
	 * @param array<string, mixed> $robots Vendor robots directives.
	 * @return array<string, mixed>
	 */
	public function vendor_robots( $robots ) {
		if ( ! is_array( $robots ) || ! ( $this->is_expired_singular_job() || $this->is_sample_singular_job() ) ) {
			return $robots;
		}

		unset( $robots['index'] );
		$robots['noindex'] = 'noindex';

		return $robots;
	}

	/* --- sitemaps --------------------------------------------------------- */

	/**
	 * Core sitemap: restrict the job provider's query to open jobs.
	 *
	 * @param array<string, mixed> $args      Query args.
	 * @param string               $post_type Post type being generated.
	 * @return array<string, mixed>
	 */
	public function sitemap_query_args( $args, $post_type ) {
		if ( JobPostType::POST_TYPE !== $post_type || ! is_array( $args ) ) {
			return $args;
		}

		// Another plugin may already be filtering this provider; keep its
		// clause rather than overwriting it.
		$open = JobFields::open_jobs_meta_query();
		if ( ! empty( $args['meta_query'] ) ) {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- sitemap generation, not a page request.
				'relation' => 'AND',
				$args['meta_query'],
				$open,
			);

			return $args;
		}

		$args['meta_query'] = $open; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- sitemap generation, not a page request.

		return $args;
	}

	/**
	 * Yoast sitemap: add expired jobs to its exclusion list.
	 *
	 * @param array<int, int|string> $ids Post ids Yoast already excludes.
	 * @return array<int, int>
	 */
	public function excluded_sitemap_ids( $ids ) {
		$ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();

		return array_values( array_unique( array_merge( $ids, $this->expired_job_ids() ) ) );
	}

	/**
	 * Rank Math sitemap: drop the entry for an expired job.
	 *
	 * The object is deliberately NOT type-hinted as `WP_Post`: Rank Math's
	 * sitemap provider runs its own `$wpdb` query and passes the raw `stdClass`
	 * rows, so an `instanceof WP_Post` check would quietly match nothing and
	 * leave every expired job in the sitemap.
	 *
	 * @param array<string, mixed>|string $url    Sitemap entry.
	 * @param string                      $type   Entry type (post/term/user).
	 * @param object|mixed                $object The object being listed.
	 * @return array<string, mixed>|string|false False drops the entry.
	 */
	public function rank_math_sitemap_entry( $url, $type, $object ) {
		if ( 'post' !== $type || ! is_object( $object ) ) {
			return $url;
		}
		if ( ! isset( $object->ID, $object->post_type ) || JobPostType::POST_TYPE !== $object->post_type ) {
			return $url;
		}

		return $this->is_expired( (int) $object->ID ) ? false : $url;
	}

	/**
	 * AIOSEO sitemap: drop entries for expired jobs.
	 *
	 * AIOSEO's entries carry no post id — only a `loc` permalink — so the match
	 * is by URL, normalised for a trailing slash.
	 *
	 * @param array<int, mixed> $entries   Sitemap entries.
	 * @param string            $post_type Post type being generated.
	 * @return array<int, mixed>
	 */
	public function aioseo_sitemap_entries( $entries, $post_type ) {
		if ( JobPostType::POST_TYPE !== $post_type || ! is_array( $entries ) ) {
			return $entries;
		}

		$expired = $this->expired_job_urls();
		if ( empty( $expired ) ) {
			return $entries;
		}

		$kept = array_filter(
			$entries,
			static function ( $entry ) use ( $expired ) {
				if ( ! is_array( $entry ) || ! isset( $entry['loc'] ) ) {
					return true;
				}

				return ! in_array( untrailingslashit( (string) $entry['loc'] ), $expired, true );
			}
		);

		return array_values( $kept );
	}

	/* --- the predicate ----------------------------------------------------- */

	/**
	 * Whether the current request is a sample job's page. Only staff can open
	 * one (its status is not public), but the page must still never be
	 * indexable: a crawler holding a logged-in session, or a page cache that
	 * stored the staff copy, would otherwise carry it into an index.
	 *
	 * @return bool
	 */
	public function is_sample_singular_job() {
		return is_singular( JobPostType::POST_TYPE ) && SampleJobs::is_sample( get_queried_object_id() );
	}

	/**
	 * Whether the current request is a single, expired job page.
	 *
	 * @return bool
	 */
	public function is_expired_singular_job() {
		if ( ! is_singular( JobPostType::POST_TYPE ) ) {
			return false;
		}

		return $this->is_expired( get_queried_object_id() );
	}

	/**
	 * Whether a job has closed.
	 *
	 * @param int $post_id Job id.
	 * @return bool
	 */
	private function is_expired( $post_id ) {
		return JobEligibility::is_expired( $this->fields->closing_date( (int) $post_id ) );
	}

	/**
	 * Published jobs that have closed. Memoised — the sitemap filters can each
	 * be called many times in one request.
	 *
	 * @return array<int, int>
	 */
	private function expired_job_ids() {
		if ( null !== $this->expired_ids ) {
			return $this->expired_ids;
		}

		$ids = get_posts(
			array(
				'post_type'              => JobPostType::POST_TYPE,
				'post_status'            => 'publish',
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'meta_query'             => JobFields::expired_jobs_meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- sitemap generation, not a page request.
			)
		);

		$this->expired_ids = array_map( 'intval', (array) $ids );

		return $this->expired_ids;
	}

	/**
	 * Permalinks of expired jobs, without trailing slashes.
	 *
	 * @return array<int, string>
	 */
	private function expired_job_urls() {
		$urls = array();
		foreach ( $this->expired_job_ids() as $id ) {
			$urls[] = untrailingslashit( (string) get_permalink( $id ) );
		}

		return $urls;
	}
}
