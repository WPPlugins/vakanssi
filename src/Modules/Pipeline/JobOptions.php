<?php
/**
 * Job selector option labels (disambiguated when titles collide).
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Modules\Jobs\JobFields;
use Vakanssi\Modules\Jobs\JobPostType;
use Vakanssi\Modules\Jobs\SampleJobs;
use Vakanssi\Modules\Jobs\TermNames;
use Vakanssi\Support\Iso;
use Vakanssi\Support\JobTitle;
use Vakanssi\Support\PlainText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds unambiguous labels for the board's job selector. Most sites never hit
 * the duplicate case, but recruiters do reopen the same title (e.g. "Senior PHP
 * Engineer" for two different locations) — plain titles would then be
 * indistinguishable in the dropdown.
 *
 * {@see labels()} and {@see location_for()} are pure functions (unit-testable
 * without WordPress); {@see for_selector()} is the only WordPress-aware entry
 * point.
 */
final class JobOptions {

	/**
	 * Add a `label` to each row: the title, unless the title repeats — then
	 * "{title} — {location}", falling back to "{title} — #{id}" when the
	 * location is also empty. If two rows still end up with the same label
	 * (title and location both collide), " (#{id})" is appended to each
	 * colliding row so labels are always distinguishable.
	 *
	 * @param array<int, array{id:int, title:string, location:string}> $jobs Job rows.
	 * @return array<int, array{id:int, title:string, location:string, label:string}>
	 */
	public static function labels( array $jobs ) {
		$counts = array();
		foreach ( $jobs as $job ) {
			$title            = (string) $job['title'];
			$counts[ $title ] = ( $counts[ $title ] ?? 0 ) + 1;
		}

		$rows = array_map(
			static function ( $job ) use ( $counts ) {
				$title    = (string) $job['title'];
				$location = (string) ( $job['location'] ?? '' );
				$label    = $title;

				if ( $counts[ $title ] > 1 ) {
					$label = '' !== $location
						? $title . ' · ' . $location
						: $title . ' · #' . (int) $job['id'];
				}

				$job['label'] = $label;

				return $job;
			},
			$jobs
		);

		$label_counts = array();
		foreach ( $rows as $row ) {
			$label_counts[ $row['label'] ] = ( $label_counts[ $row['label'] ] ?? 0 ) + 1;
		}

		return array_map(
			static function ( $row ) use ( $label_counts ) {
				if ( $label_counts[ $row['label'] ] > 1 ) {
					$row['label'] .= ' (#' . (int) $row['id'] . ')';
				}

				return $row;
			},
			$rows
		);
	}

	/**
	 * Resolve the location shown for a job: the display-label meta when set,
	 * otherwise the structured locality/country pair — mirroring
	 * {@see \Vakanssi\Modules\Jobs\Shortcodes::row_location()} so the selector
	 * label matches what recruiters see on the front end.
	 *
	 * Pure and WordPress-free so it is unit-testable alongside {@see labels()}.
	 *
	 * @param string $display  Display-label meta value.
	 * @param string $locality Structured locality (city) value.
	 * @param string $country  Structured country code value.
	 * @return string
	 */
	public static function location_for( $display, $locality, $country ) {
		if ( '' !== $display ) {
			return $display;
		}

		// Resolved to a country NAME, matching the listing row. Iso's names
		// go through __(), which the unit suite stubs, so this stays
		// unit-testable.
		return implode( ', ', array_filter( array( $locality, Iso::country_name( $country ) ) ) );
	}

	/**
	 * Published jobs, and the setup wizard's sample jobs, for the board's job
	 * selector, labeled via {@see labels()}.
	 *
	 * Sample jobs are not published (SampleJobs), but the sample applications
	 * belong to them, so a board that dropped them could not filter to the
	 * very data someone added sample content to explore. Their title says so.
	 *
	 * @return array<int, array{id: int, title: string, label: string}>
	 */
	public static function for_selector() {
		$posts = get_posts(
			array(
				'post_type'      => JobPostType::POST_TYPE,
				'post_status'    => array( 'publish', SampleJobs::STATUS ),
				'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- bounded job list for the board selector.
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);

		$rows = array_map(
			static function ( $job ) {
				return array(
					'id'       => (int) $job->ID,
					// Plain text: the board's selector renders it from JSON as
					// text, and the inbox's <select> passes it through esc_html().
					// An untitled job reads "(no title)", not as a blank option;
					// a sample job (hidden from visitors) is marked as one.
					'title'    => SampleJobs::STATUS === $job->post_status
						/* translators: %s: job title. Marks a sample job in the board's job selector. */
						? sprintf( __( '%s (sample)', 'vakanssi' ), JobTitle::label( PlainText::from_html( get_the_title( $job ) ) ) )
						: JobTitle::label( PlainText::from_html( get_the_title( $job ) ) ),
					// Plain text, as the title: a city or label copied from a
					// term name is stored HTML-encoded ("Haifa &amp; Krayot").
					'location' => self::location_for(
						TermNames::plain_text( get_post_meta( $job->ID, JobFields::META_DISPLAY_LABEL, true ) ),
						TermNames::plain_text( get_post_meta( $job->ID, JobFields::META_LOCALITY, true ) ),
						(string) get_post_meta( $job->ID, JobFields::META_COUNTRY, true )
					),
				);
			},
			$posts
		);

		return array_map(
			static function ( $row ) {
				unset( $row['location'] );
				return $row;
			},
			self::labels( $rows )
		);
	}
}
