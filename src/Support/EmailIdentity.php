<?php
/**
 * Email identity normalisation.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Derives the normalised identity used to deduplicate candidates.
 *
 * The normalised value (not the display email) backs the unique key on the
 * candidates table, so two superficially-different addresses for the same person
 * collapse to one record. An un-parseable or empty address yields an empty
 * string, which callers store as NULL — NULLs are exempt from the unique key, so
 * email-less candidates remain distinct.
 *
 * Normalisation rules:
 *   - trim + lower-case the whole address;
 *   - drop a `+tag` sub-address from the local part;
 *   - for Gmail/Googlemail, remove dots from the local part and canonicalise the
 *     domain to `gmail.com` (Gmail ignores both).
 */
final class EmailIdentity {

	/**
	 * Domains treated as Gmail for dot/sub-address normalisation.
	 *
	 * @var string[]
	 */
	private static $gmail_domains = array( 'gmail.com', 'googlemail.com' );

	/**
	 * Normalise an email address to its identity form.
	 *
	 * @param string $email Raw email address.
	 * @return string Normalised identity, or '' when not a usable address.
	 */
	public static function normalize( $email ) {
		$email = strtolower( trim( (string) $email ) );

		if ( '' === $email || substr_count( $email, '@' ) !== 1 ) {
			return '';
		}

		list( $local, $domain ) = explode( '@', $email, 2 );

		if ( '' === $local || '' === $domain ) {
			return '';
		}

		// Strip a "+tag" sub-address.
		$plus = strpos( $local, '+' );
		if ( false !== $plus ) {
			$local = substr( $local, 0, $plus );
		}

		// Gmail ignores dots in the local part and treats googlemail as gmail.
		if ( in_array( $domain, self::$gmail_domains, true ) ) {
			$local  = str_replace( '.', '', $local );
			$domain = 'gmail.com';
		}

		if ( '' === $local ) {
			return '';
		}

		$normalized = $local . '@' . $domain;

		/**
		 * Filter the normalised candidate-email identity.
		 *
		 * @param string $normalized The normalised value.
		 * @param string $email      The original (lower-cased, trimmed) address.
		 */
		return (string) apply_filters( 'vakanssi/candidate/email_identity', $normalized, $email );
	}
}
