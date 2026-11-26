<?php
/**
 * Shared application row shaper.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Support\JobTitle;
use Vakanssi\Support\Monogram;
use Vakanssi\Support\PlainText;
use Vakanssi\Support\SiteLanguage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalises a raw `applications` (+ optionally joined `candidates`) DB row
 * into the API shape shared by every surface that lists or shows an
 * application: {@see \Vakanssi\Rest\Routes\ApplicationsController} (list +
 * drawer) and any other feed of application rows. Extracted so the shape
 * can never fork between callers — change it once, here, and every surface
 * picks it up; each caller's own tests (see class docblock in the two
 * consuming call sites) guard against a behaviour regression on extraction.
 *
 * Two input-row variants are supported (unchanged from before the
 * extraction):
 *  - a JOIN-backed row (the list query, and the like) that
 *    additionally carries `has_cv`, `is_new`, and `related_count`;
 *  - the single-application drawer's repository row (no JOIN, no those
 *    three keys) — they are omitted from the output entirely rather than
 *    false-defaulted, since the query never actually checked them.
 *
 * Needs no database (only `Monogram`, itself WP-free, `__()` for the
 * source names and `wp_date()` for the display date; source_from_input()
 * also reads the site language's catalogue when the request is in another
 * language) so it stays unit-testable without one.
 */
final class ApplicationShape {

	/**
	 * Shape one row.
	 *
	 * @param array<string, mixed> $row Row: application columns, plus (when
	 *                                   joined) the candidate's first_name/
	 *                                   last_name/email and the has_cv/is_new/
	 *                                   related_count subquery columns.
	 * @return array<string, mixed>
	 */
	public static function shape( array $row ) {
		$name = trim( ( isset( $row['first_name'] ) ? $row['first_name'] : '' ) . ' ' . ( isset( $row['last_name'] ) ? $row['last_name'] : '' ) );

		$shaped = array(
			'id'                 => (int) $row['id'],
			'job_id'             => (int) $row['job_id'],
			// Stored as get_the_title() returns it (`&#8217;`); the board and
			// drawer render this JSON as text, so it is decoded once here.
			'job_title'          => PlainText::from_html( self::job_title( $row ) ),
			'candidate_id'       => (int) $row['candidate_id'],
			'candidate_name'     => $name,
			'email'              => isset( $row['email'] ) ? $row['email'] : '',
			'stage_id'           => (int) $row['stage_id'],
			'status'             => isset( $row['status'] ) ? $row['status'] : 'active',
			'rating'             => (int) $row['rating'],
			'source'             => isset( $row['source'] ) ? (string) $row['source'] : '',
			'source_label'       => self::source_label( isset( $row['source'] ) ? (string) $row['source'] : '' ),
			// What the drawer's Edit details Source input shows (source_field()).
			'source_field'       => self::source_field( isset( $row['source'] ) ? (string) $row['source'] : '' ),
			'created_at'         => isset( $row['created_at'] ) ? $row['created_at'] : null,
			// The applied date as the board and the drawer print it, in the
			// site's time zone and date format (the printed sheet's date).
			// Here, so every feed of these rows carries it: the list and the
			// drawer, and the live updates that add a card to the board.
			'created_at_display' => vakanssi_site_date( isset( $row['created_at'] ) ? (string) $row['created_at'] : '' ),
			// The calendar day (Y-m-d) it arrived on in the site's time zone,
			// which the board card counts "today" and "3d ago" from.
			'created_day'        => vakanssi_site_date( isset( $row['created_at'] ) ? (string) $row['created_at'] : '', 'Y-m-d' ),
			'updated_at'         => isset( $row['updated_at'] ) ? $row['updated_at'] : null,
			'monogram'           => Monogram::for_candidate( (int) $row['candidate_id'], $name ),
		);

		// `has_cv` is only present on the JOIN-backed list/delta query; the
		// drawer's repository row (ApplicationRepository::find(), no JOIN)
		// doesn't carry it, so we omit the key entirely rather than emit a
		// false negative.
		if ( array_key_exists( 'has_cv', $row ) ) {
			$shaped['has_cv'] = (bool) $row['has_cv'];
		}

		// The row versions the board orders live changes by: `stage_version`
		// for the stage and status, `details_key` (application, candidate
		// details counters, compared in that order) for the name and email.
		// Present when the query read them.
		if ( isset( $row['stage_version'] ) ) {
			$shaped['stage_version'] = (int) $row['stage_version'];
		}
		if ( isset( $row['details_version'], $row['candidate_details_version'] ) ) {
			$shaped['details_key'] = array( (int) $row['details_version'], (int) $row['candidate_details_version'] );
		}

		if ( array_key_exists( 'anonymized', $row ) ) {
			$shaped['anonymized'] = (bool) $row['anonymized'];
		}
		if ( array_key_exists( 'is_new', $row ) ) {
			$shaped['is_new'] = (bool) $row['is_new'];
		}

		// Present only on the JOIN-backed query; drives the card's "+N other
		// applications" pill.
		if ( array_key_exists( 'related_count', $row ) ) {
			$shaped['related_count'] = (int) $row['related_count'];
		}

		return $shaped;
	}

	/**
	 * The row's job title: its snapshot, or the job's current title when the
	 * snapshot is empty.
	 *
	 * The snapshot is written once, when the application is created, so a job
	 * that was untitled then and has been named since would otherwise reach
	 * the board as an empty title (shown as "(no title)") while the list,
	 * the drawer history and the exports show its name. Still '' when the job
	 * has no title now either; the display fallback lives in the client.
	 *
	 * @param array<string, mixed> $row Application row.
	 * @return string
	 */
	private static function job_title( array $row ) {
		$title = isset( $row['job_title'] ) ? (string) $row['job_title'] : '';
		// The same blank rule as JobTitle (a no-break or zero-width space is
		// no title), so the board and the server screens agree.
		if ( JobTitle::is_blank( $title ) && ! empty( $row['job_id'] ) ) {
			$title = JobTitle::current( (int) $row['job_id'] );
		}

		return $title;
	}

	/**
	 * People-facing names for the `status` values the plugin writes.
	 *
	 * `active`, `hired` and `rejected` come from
	 * {@see StageService::status_for_type()}; `withdrawn` from
	 * {@see ApplicationService::set_status()}. The same four words the drawer's
	 * status badges use (statusLabel() in pipeline.js).
	 *
	 * @return array<string, string>
	 */
	public static function status_labels() {
		return array(
			'active'    => __( 'Active', 'vakanssi' ),
			'hired'     => __( 'Hired', 'vakanssi' ),
			'rejected'  => __( 'Rejected', 'vakanssi' ),
			'withdrawn' => __( 'Withdrawn', 'vakanssi' ),
		);
	}

	/**
	 * The name to show for one stored `status` value.
	 *
	 * A known value gets its name (matched ignoring case and surrounding
	 * spaces). Anything else was written outside the plugin, so it is shown
	 * de-slugged ("on_hold" reads "On hold") rather than dropped, and a blank
	 * value reads as a dash, never an empty cell.
	 *
	 * @param string $status Stored `status` value.
	 * @return string
	 */
	public static function status_label( $status ) {
		$trimmed = trim( (string) $status );
		if ( '' === $trimmed ) {
			return '—';
		}

		$labels = self::status_labels();
		$key    = strtolower( $trimmed );
		if ( isset( $labels[ $key ] ) ) {
			return $labels[ $key ];
		}

		return ucfirst( str_replace( array( '_', '-' ), ' ', strtolower( $trimmed ) ) );
	}

	/**
	 * People-facing names for the `source` values the plugin itself writes.
	 *
	 * One list for every surface that shows an application's source to a
	 * person (the drawer, the printed sheet, Hiring HQ), so the same stored
	 * value cannot read "Careers page" on one screen and "native" on another.
	 *
	 * @return array<string, string>
	 */
	public static function source_labels() {
		return array(
			'native'       => __( 'Careers page', 'vakanssi' ),
			'careers_page' => __( 'Careers page', 'vakanssi' ),
			'manual'       => __( 'Added manually', 'vakanssi' ),
			'linkedin'     => __( 'LinkedIn', 'vakanssi' ),
			'indeed'       => __( 'Indeed', 'vakanssi' ),
			'referral'     => __( 'Referral', 'vakanssi' ),
			'sourced'      => __( 'Sourced', 'vakanssi' ),
			'import'       => __( 'Imported', 'vakanssi' ),
			'wpjm'         => __( 'Imported from WP Job Manager', 'vakanssi' ),
			'wpjo'         => __( 'Imported from HireZoot', 'vakanssi' ),
			'sjb'          => __( 'Imported from Simple Job Board', 'vakanssi' ),
			'workable'     => __( 'Imported from Workable', 'vakanssi' ),
			'csv'          => __( 'Imported from a CSV file', 'vakanssi' ),
		);
	}

	/**
	 * The name to show for one stored `source` value.
	 *
	 * A value the plugin writes gets its name (matched ignoring case and
	 * surrounding spaces). An unknown slug is de-slugged: letters and digits
	 * joined by `_` or `-` in any case (`job_fair_2026`, `JOB-FAIR`), or one
	 * all-lowercase word (`facebook`), reads "Job fair 2026", "Job fair",
	 * "Facebook"; it is still the customer's data. Case is ignored because
	 * Hiring HQ groups sources by a case-insensitive column, so `JOB_FAIR` and
	 * `job_fair` are one row there and must be one name everywhere. Typed text
	 * that reads as a known source's name in any language it goes by
	 * ({@see source_names()}), ignoring case and surrounding spaces, gets that
	 * source's name: "careers page" reads "Careers page", one name everywhere.
	 * Anything else ("LinkedIn Ads", "SEO") was typed by a person into the
	 * free-text source field, so it is shown exactly as stored.
	 *
	 * @param string $source Stored `source` value.
	 * @return string
	 */
	public static function source_label( $source ) {
		$source = (string) $source;
		$labels = self::source_labels();
		$key    = strtolower( trim( $source ) );

		if ( isset( $labels[ $key ] ) ) {
			return $labels[ $key ];
		}

		// Typed text that reads as a known source's name ("careers page") is
		// that source, as the drawer's Edit details would store it
		// ({@see source_from_input()}): one name, so one row wherever sources are counted.
		foreach ( self::source_names() as $known => $names ) {
			if ( in_array( $key, array_map( 'strtolower', $names ), true ) ) {
				return $labels[ $known ];
			}
		}

		$trimmed = trim( $source );
		if ( 1 === preg_match( '/^[a-z0-9]+(?:[_-][a-z0-9]+)+$/i', $trimmed ) || 1 === preg_match( '/^[a-z0-9]+$/', $trimmed ) ) {
			return ucfirst( str_replace( array( '_', '-' ), ' ', strtolower( $trimmed ) ) );
		}

		return $source;
	}

	/**
	 * The English names of the known sources, untranslated.
	 *
	 * The same words as {@see source_labels()} before translation, so a name
	 * typed in English means its source in any admin language (a Hebrew admin
	 * typing "Careers page" over `native` changes nothing, and typing
	 * "Referral" stores `referral`). DrawerSourceShownByNameTest checks that
	 * the two lists match under en_US.
	 *
	 * @return array<string, string>
	 */
	public static function source_names_english() {
		return array(
			'native'       => 'Careers page',
			'careers_page' => 'Careers page',
			'manual'       => 'Added manually',
			'linkedin'     => 'LinkedIn',
			'indeed'       => 'Indeed',
			'referral'     => 'Referral',
			'sourced'      => 'Sourced',
			'import'       => 'Imported',
			'wpjm'         => 'Imported from WP Job Manager',
			'wpjo'         => 'Imported from HireZoot',
			'sjb'          => 'Imported from Simple Job Board',
			'workable'     => 'Imported from Workable',
			'csv'          => 'Imported from a CSV file',
		);
	}

	/**
	 * Every name each known source goes by: its name in the admin's language
	 * ({@see source_labels()}), in English, and in the site's language when
	 * the request is in another one. The names a typed source is matched
	 * against, by {@see source_from_input()} and by any list that merges
	 * sources by meaning.
	 *
	 * @return array<string, array<int, string>> Key => its names, admin's language first.
	 */
	public static function source_names() {
		$english = self::source_names_english();
		$site    = self::source_names_in_site_language();

		$out = array();
		foreach ( self::source_labels() as $key => $label ) {
			$names = array( (string) $label );
			foreach ( array( $english, $site ) as $more ) {
				if ( isset( $more[ $key ] ) && ! in_array( $more[ $key ], $names, true ) ) {
					$names[] = (string) $more[ $key ];
				}
			}
			$out[ $key ] = $names;
		}

		return $out;
	}

	/**
	 * The known source names in the site's language, when the request is in
	 * another one; empty otherwise (source_labels() already holds them).
	 *
	 * So an admin who uses English on a Hebrew site, typing the Hebrew name a
	 * colleague sees, means that source too. Read from the site language's
	 * catalogue without switching the request's locale
	 * ({@see SiteLanguage::translate()}).
	 *
	 * @return array<string, string>
	 */
	private static function source_names_in_site_language() {
		$site = get_locale();
		if ( determine_locale() === $site ) {
			return array();
		}

		return SiteLanguage::translate( self::source_names_english(), $site );
	}

	/**
	 * What the drawer's Edit details Source input shows for a stored value.
	 *
	 * A known key ({@see source_labels()}, matched ignoring case and
	 * surrounding spaces) shows its name, so `native` reads "Careers page".
	 * Anything else is free text and shows exactly as stored: unlike
	 * {@see source_label()} it is not de-slugged, so `LinkedIn-Ads` stays
	 * `LinkedIn-Ads` and an edit keeps its spelling.
	 *
	 * @param string $source Stored `source` value.
	 * @return string
	 */
	public static function source_field( $source ) {
		$source = (string) $source;
		$labels = self::source_labels();
		$key    = strtolower( trim( $source ) );

		return isset( $labels[ $key ] ) ? $labels[ $key ] : $source;
	}

	/**
	 * The value to store for a source submitted from the drawer's Edit
	 * details, whose input shows {@see source_field()}.
	 *
	 * A known key is shown by its name, so a client that posts the field back
	 * unchanged posts the name; that name keeps the stored key, and so does
	 * any other key with the same name (`careers_page` and `native` both read
	 * "Careers page"). A name of another known source, in the admin's
	 * language, in the site's language or in English, stores that source's
	 * key, the first one with the name. Names
	 * are matched ignoring case and surrounding spaces, so any text that reads
	 * as a known name becomes its key, including old free text such as
	 * "Careers page" edited to "careers page". Everything else is stored
	 * exactly as typed, case included: free text is shown as stored, so
	 * `facebook` edited to "Facebook" saves "Facebook".
	 *
	 * @param string $input   Submitted value, already sanitized.
	 * @param string $current The application's stored `source`.
	 * @return string
	 */
	public static function source_from_input( $input, $current ) {
		$input   = (string) $input;
		$current = (string) $current;
		$folded  = strtolower( trim( $input ) );

		if ( '' === $folded || $input === $current ) {
			return $input;
		}

		$labels      = self::source_labels();
		$current_key = strtolower( trim( $current ) );

		foreach ( self::source_names() as $key => $names ) {
			$label = $labels[ $key ];
			if ( ! in_array( $folded, array_map( 'strtolower', $names ), true ) ) {
				continue;
			}

			// The stored value is a known key with this same name: no change.
			if ( isset( $labels[ $current_key ] ) && $labels[ $current_key ] === $label ) {
				return $current;
			}

			return (string) $key;
		}

		return $input;
	}
}
