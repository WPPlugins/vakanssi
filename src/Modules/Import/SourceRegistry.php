<?php
/**
 * Import-source registry & detection.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import;

use Vakanssi\Modules\Import\Sources\SimpleJobBoardSource;
use Vakanssi\Modules\Import\Sources\SourceInterface;
use Vakanssi\Modules\Import\Sources\WpJobManagerSource;
use Vakanssi\Modules\Import\Sources\WpJobOpeningsSource;
use Vakanssi\Modules\Jobs\JobPostType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Knows every competitor-import source and detects which ones have data on
 * this install.
 *
 * Detection queries `wp_posts` post-type counts DIRECTLY (via
 * `wp_count_posts()`, which works for unregistered types), so a source is
 * still detected — and importable — after its plugin has been deactivated.
 * Row-fetching also bypasses `WP_Query`, because custom post statuses (e.g.
 * WPJO's `expired` jobs or `shortlisted` applications) are invisible to it
 * once the source plugin no longer registers them.
 */
class SourceRegistry {

	/**
	 * Post statuses that never represent importable source rows.
	 *
	 * @var string[]
	 */
	const IGNORED_STATUSES = array( 'trash', 'auto-draft', 'inherit' );

	/**
	 * All registered import sources, keyed by source key.
	 *
	 * Built fresh on every call — deliberately NOT memoised: sources carry
	 * small per-run state (e.g. WP Job Manager's once-per-batch company
	 * warning), and a static instance cache would stretch "once per batch
	 * request" into "once per process" under tests and WP-CLI.
	 *
	 * @return array<string, SourceInterface>
	 */
	public static function sources() {
		$sources = array( new WpJobOpeningsSource(), new SimpleJobBoardSource(), new WpJobManagerSource() );

		/**
		 * Filter the registered import sources.
		 *
		 * @param SourceInterface[] $sources Source instances.
		 */
		$sources = (array) apply_filters( 'vakanssi/import/sources', $sources );

		$keyed = array();
		foreach ( $sources as $source ) {
			if ( $source instanceof SourceInterface && ! isset( $keyed[ $source->key() ] ) ) {
				$keyed[ $source->key() ] = $source;
			}
		}

		return $keyed;
	}

	/**
	 * Which other hiring plugin's job list this content already renders, if any.
	 *
	 * The single answer to "does this page already show somebody else's jobs?"
	 * — asked both when ranking pages to suggest as a careers page and when
	 * deciding whether to append our own embed to one. Those two questions
	 * used to be answered by different code that disagreed, which is how the
	 * wizard came to recommend a page holding `[jobs]` and then stack a second
	 * board beneath it.
	 *
	 * Deliberately content-only: it does NOT check whether the other plugin is
	 * active. A leftover shortcode from a deactivated plugin renders as inert
	 * text rather than a listing, but a page still carrying it is one the user
	 * is mid-migration on, and quietly appending a second list there is the
	 * same unwanted surprise.
	 *
	 * @param string $content Post content to inspect.
	 * @return string Translated plugin label, or '' when nothing matches.
	 */
	public static function listing_source_label( $content ) {
		$content = (string) $content;
		if ( '' === $content ) {
			return '';
		}

		foreach ( self::sources() as $source ) {
			if ( ! method_exists( $source, 'listing_markers' ) ) {
				continue;
			}

			foreach ( (array) $source->listing_markers() as $marker ) {
				$marker = (string) $marker;
				if ( '' === $marker ) {
					continue;
				}

				// A shortcode opener must be followed by a delimiter, so
				// `[jobs` cannot match `[jobsearch]`. Anything else (a block
				// comment name) is a plain substring.
				$found = '[' === $marker[0]
					? (bool) preg_match( '/' . preg_quote( $marker, '/' ) . '[\s\]\/]/', $content )
					: false !== strpos( $content, $marker );

				if ( $found ) {
					return (string) $source->label();
				}
			}
		}

		return '';
	}

	/**
	 * Get a single source by key.
	 *
	 * @param string $key Source key.
	 * @return SourceInterface|null
	 */
	public static function get( $key ) {
		$sources = self::sources();

		return isset( $sources[ $key ] ) ? $sources[ $key ] : null;
	}

	/**
	 * Detect the sources that have importable data on this install.
	 *
	 * Only sources with at least one job are reported.
	 *
	 * @return array<int, array{key: string, label: string, jobs: int, applications: int}>
	 */
	public static function detect_all() {
		$detected = array();

		foreach ( self::sources() as $source ) {
			$jobs = self::count_posts_of_type( $source->jobs_post_type() );
			if ( $jobs <= 0 ) {
				continue;
			}

			$detected[] = array(
				'key'          => $source->key(),
				'label'        => $source->label(),
				'jobs'         => $jobs,
				'applications' => self::count_posts_of_type( $source->applications_post_type() ),
			);
		}

		return $detected;
	}

	/**
	 * Post types WordPress core (and common non-hiring plugins) own, which a
	 * job-name heuristic must never mistake for importable hiring data.
	 *
	 * @var string[]
	 */
	const CORE_POST_TYPES = array(
		'post',
		'page',
		'attachment',
		'revision',
		'nav_menu_item',
		'custom_css',
		'customize_changeset',
		'oembed_cache',
		'user_request',
		'wp_block',
		'wp_template',
		'wp_template_part',
		'wp_global_styles',
		'wp_navigation',
		'wp_font_family',
		'wp_font_face',
		'product',
		'shop_order',
	);

	/**
	 * Hiring-plugin data we recognise but don't yet have an importer for.
	 *
	 * Detection can't introspect a plugin that isn't running, but it CAN see
	 * that job-shaped rows exist. This surfaces "we found data from something
	 * we don't support yet" instead of staying silent — the honest answer for
	 * a source Vakanssi has no adapter for. A heuristic pass (see
	 * {@see detect_unsupported()}) catches the long tail; this map only exists
	 * to give the well-known ones a proper name in the notice.
	 *
	 * @var array<string, string>
	 */
	const KNOWN_UNSUPPORTED = array(
		'jb-post'       => 'JobBoardWP',
		'noo_job'       => 'Jobmonster',
		'job'           => 'Careerfy / Jobster',
		'jobseeker_job' => 'JobSearch (WPJobSearch)',
		'wpjb_job'      => 'WP Job Board',
		'et_job'        => 'WP Job Portal',
		'jobsearch-job' => 'JobSearch',
	);

	/**
	 * Job-shaped data from plugins Vakanssi has no importer for.
	 *
	 * Scans distinct post types with a job-ish name (excluding core types and
	 * every type our real importers already handle), so a user on an
	 * unsupported hiring plugin sees "we found data we can't import yet"
	 * rather than a silent empty screen. Named where we recognise the plugin,
	 * generic otherwise.
	 *
	 * @return array<int, array{post_type: string, label: string, jobs: int}>
	 */
	public static function detect_unsupported() {
		global $wpdb;

		$supported = array();
		foreach ( self::sources() as $source ) {
			$supported[] = $source->jobs_post_type();
			$supported[] = $source->applications_post_type();
		}
		$ignore = array_merge( self::CORE_POST_TYPES, $supported, array( JobPostType::POST_TYPE ) );

		$types = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_type FROM %i WHERE post_status NOT IN ( 'trash', 'auto-draft', 'inherit' )", $wpdb->posts ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off admin scan for unsupported hiring data; no user input.

		$found = array();
		foreach ( $types as $type ) {
			$type = (string) $type;
			if ( in_array( $type, $ignore, true ) ) {
				continue;
			}
			$known = isset( self::KNOWN_UNSUPPORTED[ $type ] );
			// A known-unsupported signature counts regardless of name; the
			// long tail must look job-ish to avoid flagging unrelated CPTs.
			if ( ! $known && ! preg_match( '/job|career|vacan|position|hiring|recruit|opening|applicant/i', $type ) ) {
				continue;
			}
			$count = self::count_posts_of_type( $type );
			if ( $count <= 0 ) {
				continue;
			}
			$found[] = array(
				'post_type' => $type,
				'label'     => $known ? self::KNOWN_UNSUPPORTED[ $type ] : $type,
				'jobs'      => $count,
			);
		}

		/**
		 * Filter the unsupported job-data sources surfaced to the user.
		 *
		 * @param array<int, array{post_type: string, label: string, jobs: int}> $found Detected unsupported sources.
		 */
		return (array) apply_filters( 'vakanssi/import/unsupported', $found );
	}

	/**
	 * Count importable posts of a (possibly unregistered) post type.
	 *
	 * Reads `wp_posts` directly, like next_batch_ids(): custom statuses of a
	 * deactivated plugin must count, and wp_count_posts() caches per type —
	 * a count taken before source rows appear would go stale within the
	 * request. Trash/auto-draft/inherit are excluded; every other status
	 * (including custom ones like `expired`) counts as importable.
	 *
	 * @param string $post_type Post type.
	 * @return int
	 */
	public static function count_posts_of_type( $post_type ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only COUNT(*) of one post type in wp_posts, every status except trash, auto-draft and inherit, in one query; not taken from wp_count_posts(), which keeps a per-request cache (see the docblock).
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE post_type = %s AND post_status NOT IN ( ' . implode( ',', array_fill( 0, count( self::IGNORED_STATUSES ), '%s' ) ) . ' )',
				array_merge( array( $wpdb->posts, (string) $post_type ), self::IGNORED_STATUSES )
			)
		);
	}

	/**
	 * The next batch of importable source post ids after a cursor, ascending.
	 *
	 * Reads `wp_posts` directly: `WP_Query` silently drops post statuses that
	 * are not registered, which would hide source rows in custom statuses once
	 * the source plugin is deactivated. Read-only — source data is never
	 * modified.
	 *
	 * @param string $post_type Source post type.
	 * @param int    $after_id  Cursor: only ids greater than this are returned.
	 * @param int    $limit     Maximum ids to return.
	 * @return int[]
	 */
	public static function post_ids_after( $post_type, $after_id, $limit ) {
		global $wpdb;

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read-only cursor scan over wp_posts; WP_Query cannot see unregistered custom statuses, and a live batch cursor must not be cached.
			$wpdb->prepare(
				"SELECT ID FROM %i WHERE post_type = %s AND post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) AND ID > %d ORDER BY ID ASC LIMIT %d",
				array( $wpdb->posts, (string) $post_type, (int) $after_id, max( 1, (int) $limit ) )
			)
		);

		return array_map( 'intval', (array) $ids );
	}
}
