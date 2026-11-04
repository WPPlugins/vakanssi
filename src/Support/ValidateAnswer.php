<?php
/**
 * The one rule for what a `vakanssi/intake/validate` answer means.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Turns whatever a `vakanssi/intake/validate` callback returned into a list
 * of entries, the same way for every reader.
 *
 * Only null and an empty array mean "no problem". 1.3.8 cast the answer with
 * (array), so false, '', 0 and '0' each became a one-entry list and refused
 * the application; they still refuse. The handler and any built-in listener
 * on the same filter apply this rule, so a listener that runs later never
 * swallows an earlier callback's refusal (final security review, 1.3.9).
 */
final class ValidateAnswer {

	/**
	 * @param mixed $raw What the filter, or an earlier callback, returned.
	 * @return array Entries: an array answer as given, a WP_Error or a
	 *               non-blank message as one entry, and any other value as a
	 *               WP_Error with no message, which the handler reads as a
	 *               refusal with its generic text.
	 */
	public static function entries( $raw ) {
		if ( null === $raw ) {
			return array();
		}
		if ( is_array( $raw ) ) {
			return $raw;
		}
		if ( is_wp_error( $raw ) ) {
			return array( $raw );
		}
		if ( is_string( $raw ) && '' !== trim( $raw ) && '0' !== $raw ) {
			return array( $raw );
		}
		return array( new \WP_Error( 'vakanssi_validate_refused' ) );
	}
}
