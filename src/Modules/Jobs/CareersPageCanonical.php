<?php
/**
 * Canonical URLs for a paginated careers PAGE.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stops page 2 of a careers page being canonicalised out of search.
 *
 * The listing paginates a Page with the `paged` query var, because that is the
 * only var a Page's own rewrite rules provide. Core's `rel_canonical()` only
 * knows how to express the OTHER kind of pagination -- the `page` var, which
 * splits one post's content with `<!--nextpage-->` -- so on `/careers/page/2/`
 * it emits the canonical of `/careers/`. Measured, with and without Yoast:
 *
 *   /careers/         canonical /careers/    roles 1-20
 *   /careers/page/2/  canonical /careers/    roles 21-28   <- pointed at page 1
 *
 * Every SEO plugin tested reproduced it, because they all build on the same
 * core assumption. So on any careers-page site with more than one page of
 * roles, the second page tells search engines it is a duplicate of the first,
 * and the roles only listed there drop out. The built-in `/jobs/` archive has
 * never had this problem: it is a post-type archive, which core paginates the
 * way it expects.
 *
 * Four hooks for one fact, the same fan-out `SearchVisibility` uses and for the
 * same reason: core and Yoast take `get_canonical_url`, while Rank Math and
 * All in One SEO ignore it and expose their own.
 */
class CareersPageCanonical {

	/**
	 * SEO-plugin detector.
	 *
	 * Injected rather than constructed inline purely so it can be substituted.
	 * SeoCoexistence::seo_plugin_active() answers by looking at constants, and
	 * a constant cannot be undefined once set, so a test that defines
	 * WPSEO_VERSION to prove the stand-down leaks into every test that runs
	 * after it in the same process. This seam keeps that out of the suite.
	 *
	 * @var SeoCoexistence
	 */
	private $seo;

	/**
	 * Constructor.
	 *
	 * @param SeoCoexistence|null $seo SEO-plugin detector.
	 */
	public function __construct( ?SeoCoexistence $seo = null ) {
		$this->seo = $seo ? $seo : new SeoCoexistence();
	}

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_head', array( $this, 'archive_canonical' ), 9 );
		// The four canonical filters are added once the main query is known,
		// and only on page 2+ of a careers page: see register_canonical_filters().
		add_action( 'wp', array( $this, 'register_canonical_filters' ) );
	}

	/**
	 * Add the canonical filters on page 2+ of a careers page, and nowhere else.
	 *
	 * Hooked on `wp`, when the main query is known (the way JobDetails adds its
	 * content filter), so on every other request, REST and admin included,
	 * no canonical URL ever passes through this class. Removed again when `wp`
	 * runs for a request that does not qualify (a second main query in one
	 * process, as the test suite does).
	 *
	 * @return void
	 */
	public function register_canonical_filters() {
		if ( ! $this->is_paginated_careers_page() ) {
			remove_filter( 'get_canonical_url', array( $this, 'canonical' ), 20 );
			remove_filter( 'wpseo_canonical', array( $this, 'vendor_canonical' ), 20 );
			remove_filter( 'rank_math/frontend/canonical', array( $this, 'vendor_canonical' ), 20 );
			remove_filter( 'aioseo_canonical_url', array( $this, 'vendor_canonical' ), 20 );
			return;
		}

		add_filter( 'get_canonical_url', array( $this, 'canonical' ), 20, 2 );
		add_filter( 'wpseo_canonical', array( $this, 'vendor_canonical' ), 20 );
		add_filter( 'rank_math/frontend/canonical', array( $this, 'vendor_canonical' ), 20 );
		add_filter( 'aioseo_canonical_url', array( $this, 'vendor_canonical' ), 20 );
	}

	/**
	 * Emit a canonical on the built-in jobs archive, which otherwise has none.
	 *
	 * Core's `rel_canonical()` returns early unless `is_singular()`, so a
	 * post-type archive gets no canonical at all. Every SEO plugin fills that
	 * gap, and a site running none of them therefore leaves `/jobs/` and
	 * `/jobs/page/2/` with no canonical signal, so `?utm_source=...` and any
	 * other tracking parameter reads as a separate URL. This is Vakanssi's own
	 * template, so it is Vakanssi's gap to close.
	 *
	 * Priority 9 so it prints before core's own `rel_canonical` at 10 (which
	 * will not fire here anyway), and it stands down entirely when an SEO
	 * plugin is present rather than emitting a second, competing tag.
	 *
	 * @return void
	 */
	public function archive_canonical() {
		if ( ! is_post_type_archive( JobPostType::POST_TYPE ) ) {
			return;
		}
		if ( $this->seo->seo_plugin_active() ) {
			return;
		}

		$url = get_post_type_archive_link( JobPostType::POST_TYPE );
		if ( ! $url ) {
			return;
		}

		$paged = (int) get_query_var( 'paged' );
		if ( $paged > 1 ) {
			$url = get_option( 'permalink_structure' )
				? trailingslashit( $url ) . 'page/' . $paged . '/'
				: add_query_arg( 'paged', $paged, $url );
		}

		printf( '<link rel="canonical" href="%s" />' . "\n", esc_url( $url ) );
	}

	/**
	 * Core/Yoast: `get_canonical_url` passes the post, so honour it.
	 *
	 * @param string    $url  Canonical URL.
	 * @param \WP_Post? $post Post the URL belongs to.
	 * @return string
	 */
	public function canonical( $url, $post = null ) {
		$queried = get_queried_object_id();
		if ( ! ( $post instanceof \WP_Post && (int) $post->ID !== (int) $queried ) ) {
			// This request's own canonical, not another post's.
			$url = $this->with_page_number( $url );
		}

		// esc_url() in its non-display context: the protocol allowlist and the
		// character filter run, but `&` is not turned into `&#038;`. Every HTML
		// consumer (core's rel_canonical(), Yoast, Rank Math, AIOSEO) prints the
		// value through esc_url() itself, while Rank Math also writes it into
		// its JSON-LD (@id, url), where an `&#038;` would be a wrong URL. Rank
		// Math escapes its own canonical tag the same way. A non-string or empty
		// answer is returned as it came.
		return is_string( $url ) && '' !== $url ? esc_url( $url, null, 'other' ) : $url;
	}

	/**
	 * Yoast (`wpseo_canonical`), Rank Math and All in One SEO: hooked with the
	 * URL alone.
	 *
	 * @param string $url Canonical URL.
	 * @return string
	 */
	public function vendor_canonical( $url ) {
		$url = $this->with_page_number( $url );

		// An SEO plugin switches its canonical off with false or '': returned as
		// it came. Anything else is escaped in esc_url()'s non-display context,
		// for the reason given in canonical() (Rank Math's JSON-LD reads it).
		return is_string( $url ) && '' !== $url ? esc_url( $url, null, 'other' ) : $url;
	}

	/**
	 * Append `/page/N/` when this request is page N of a careers page.
	 *
	 * @param string $url Canonical URL.
	 * @return string
	 */
	private function with_page_number( $url ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return $url;
		}
		if ( ! $this->is_paginated_careers_page() ) {
			return $url;
		}

		$paged = (int) get_query_var( 'paged' );

		// Already carries it (a theme or plugin got there first): leave it be
		// rather than producing /page/2/page/2/.
		if ( preg_match( '#/page/\d+/?$#', $url ) || false !== strpos( $url, 'paged=' ) ) {
			return $url;
		}

		// Plain permalinks have no /page/N/ segment to append to -- the site's
		// own page-2 URL is ?page_id=10&paged=2 -- and pasting one onto
		// ?page_id=10 produces a URL that does not resolve. The first draft of
		// this did exactly that, and only the test suite's default plain
		// structure caught it.
		if ( ! get_option( 'permalink_structure' ) ) {
			return add_query_arg( 'paged', $paged, $url );
		}

		// Query strings survive: a canonical of /careers/?lang=fi must become
		// /careers/page/2/?lang=fi, not /careers/?lang=fi/page/2/.
		$parts = wp_parse_url( $url );
		$query = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		$frag  = isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '';
		$base  = ( '' !== $query || '' !== $frag ) ? strtok( $url, '?#' ) : $url;

		return trailingslashit( $base ) . 'page/' . $paged . '/' . $query . $frag;
	}

	/**
	 * Whether this request is page 2+ of a Page that holds the jobs listing.
	 *
	 * Deliberately checks the stored content rather than trusting a setting:
	 * the careers page is the common case but not the only one, and a site can
	 * paginate a listing on any page it likes.
	 *
	 * @return bool
	 */
	private function is_paginated_careers_page() {
		if ( is_admin() || ! is_page() || (int) get_query_var( 'paged' ) < 2 ) {
			return false;
		}

		$careers_page = (int) vakanssi_option( 'careers_page_id', 0 );
		if ( $careers_page > 0 && is_page( $careers_page ) ) {
			return true;
		}

		$post = get_post();
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		return has_shortcode( $post->post_content, 'vakanssi_jobs' ) || has_shortcode( $post->post_content, 'vakanssi_divi_jobs' ) || has_block( 'vakanssi/jobs', $post );
	}
}
