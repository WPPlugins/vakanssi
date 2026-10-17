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

	/**
	 * Whether a stored text holds this exact address, not a longer one that
	 * contains it: `ann@company.com` is in `"email":"ann@company.com"` and in
	 * `<mailto:ann@company.com|...>`, but not in `joann@company.com` or
	 * `ann@company.com.au`. Case-insensitive, like the `LIKE` that finds the
	 * candidate rows, and byte-wise, so text that is not valid UTF-8 is still
	 * searched.
	 *
	 * A stored address holds only ASCII and never a backslash
	 * (`sanitize_email()` strips both), so a JSON escape just before it
	 * (`\u201c` for a curly quote, `\n`, `\t`) ends whatever came before,
	 * even though it ends in a letter or digit; so does a hyphen after a
	 * `\uXXXX` escape (`\u05dc-ann@`, a Hebrew prefix).
	 *
	 * @param string $text  Stored text, such as a JSON payload.
	 * @param string $email The address being erased.
	 * @return bool
	 */
	public static function appears_in( $text, $email ) {
		$email = trim( (string) $email );
		if ( '' === $email ) {
			return false;
		}

		$before = '(?:(?<![A-Za-z0-9_.+\-])|(?<=\\\\u[0-9a-fA-F]{4})|(?<=\\\\u[0-9a-fA-F]{4}-)|(?<=\\\\[nrtbf]))';
		$after  = '(?![A-Za-z0-9_\-]|\.[A-Za-z0-9])';

		return 1 === preg_match( '/' . $before . preg_quote( $email, '/' ) . $after . '/i', (string) $text );
	}
}
