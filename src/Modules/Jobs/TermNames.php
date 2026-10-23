<?php
/**
 * Department and location names: which ones become terms, and how.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Support\PlainText;
use Vakanssi\Support\VisibleText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one place a department or location name is looked up or created by
 * name: the job editor's Location picker, the CSV import and the competitor
 * importers all go through here.
 *
 * Three traps it closes:
 *
 *  - A name whose slug is empty ("???", an em dash, a no-break space) made
 *    term_exists() return the first term in the taxonomy, so the job was filed
 *    under an unrelated place or team. Such a name is refused.
 *  - A name with nothing visible in it made an invisible term. Refused too.
 *  - The terms table holds at most 200 characters, and a longer name failed
 *    to insert without a word. The name is cut to fit instead.
 *
 * term_exists() and wp_insert_term() each unslash what they are given, so the
 * name is slashed once on the way in or a backslash in it is lost.
 */
final class TermNames {

	/**
	 * Longest name the terms table stores, in characters, as WordPress stores it.
	 */
	const MAX_LENGTH = 200;

	/**
	 * The name as plain text, trimmed and cut to fit, or '' when it cannot be
	 * a term.
	 *
	 * Term names are stored HTML-encoded ("R&amp;D"), and names copied from
	 * another plugin's terms arrive that way, so the name is decoded first: the
	 * checks look at what a reader sees, and the result is safe to store as
	 * plain text.
	 *
	 * @param mixed $name Name, unslashed.
	 * @return string
	 */
	public static function usable( $name ) {
		if ( ! is_scalar( $name ) ) {
			return '';
		}

		// Cut to the column first, so a huge value (a CSV cell, a REST write)
		// costs one pass, not one per character.
		$name = trim( mb_substr( trim( PlainText::from_html( (string) $name ) ), 0, self::MAX_LENGTH, 'UTF-8' ) );
		if ( ! VisibleText::has_visible( $name ) || '' === sanitize_title( $name ) ) {
			return '';
		}

		// WordPress stores the name with &, < and > encoded, so the stored form
		// is what has to fit in the column. At most MAX_LENGTH steps.
		while ( self::stored_length( $name ) > self::MAX_LENGTH ) {
			$name = rtrim( mb_substr( $name, 0, -1, 'UTF-8' ) );
		}

		return $name;
	}

	/**
	 * A stored city, label or term name as plain text for an output that is
	 * not HTML (JSON-LD, the REST API, labels a script renders): decoded once,
	 * then with tags removed. Decoding alone turned a stored
	 * "&lt;img onerror=…&gt;" into live markup for any consumer that inserts
	 * the value as HTML. A lone "<" followed by a non-space ("<3") is lost to
	 * the tag removal; a city never needs one.
	 *
	 * @param mixed $value Stored text.
	 * @return string
	 */
	public static function plain_text( $value ) {
		return is_scalar( $value ) ? wp_strip_all_tags( PlainText::from_html( (string) $value ) ) : '';
	}

	/**
	 * A comparison key for two names: equal keys mean the same place or team
	 * (the slug test term_exists() makes, on the name as it would be stored).
	 * A name that cannot be a term (see usable()) has the key '', which never
	 * matches anything.
	 *
	 * @param mixed $name Name, plain or HTML-encoded.
	 * @return string
	 */
	public static function key( $name ) {
		$name = self::usable( $name );

		return '' === $name ? '' : sanitize_title( $name );
	}

	/**
	 * Find a term by name (slug comparison, so case and spacing do not
	 * matter), or create it.
	 *
	 * @param mixed  $name     Name, unslashed.
	 * @param string $taxonomy Taxonomy.
	 * @param bool   $created  Set to true when the term was created by this call.
	 * @return int Term id, or 0 when the name cannot be a term or the insert failed.
	 */
	public static function find_or_create( $name, $taxonomy, &$created = false ) {
		$created = false;
		$name    = self::usable( $name );
		if ( '' === $name ) {
			return 0;
		}

		$slashed  = wp_slash( $name );
		$existing = term_exists( $slashed, $taxonomy );
		if ( $existing ) {
			return (int) ( is_array( $existing ) ? $existing['term_id'] : $existing );
		}

		$inserted = wp_insert_term( $slashed, $taxonomy );
		if ( is_wp_error( $inserted ) ) {
			// Duplicate-insert race: WordPress returns a WP_Error carrying the
			// existing term id rather than failing outright, so reuse it.
			$data = $inserted->get_error_data( 'term_exists' );
			if ( $data ) {
				return (int) $data;
			}

			$fallback = term_exists( $slashed, $taxonomy );
			return $fallback ? (int) ( is_array( $fallback ) ? $fallback['term_id'] : $fallback ) : 0;
		}

		$created = true;

		return (int) $inserted['term_id'];
	}

	/**
	 * Length of the name as WordPress stores it.
	 *
	 * @param string $name Plain-text name.
	 * @return int
	 */
	private static function stored_length( $name ) {
		return mb_strlen( htmlspecialchars( $name, ENT_NOQUOTES, 'UTF-8' ), 'UTF-8' );
	}
}
