<?php
/**
 * Strict email-address input validation.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Refuses an email address that sanitising would turn into a different one.
 *
 * `sanitize_email()` is a filter, not a validator: it strips the bytes it does
 * not like and hands back whatever is left, and `is_email()` then cheerfully
 * approves the result. So an address nobody typed can end up stored and used:
 *
 *   - `daña@example.test`                    becomes `daa@example.test`
 *   - `sender@example.test\r\nBcc: victim@…` becomes `sender@example.testBccvictimexample.test`
 *   - a stray leading/trailing space is quietly eaten
 *
 * None of those are header injection (the CRLF collapses into one mangled
 * mailbox rather than a second header), but every one of them silently
 * redirects mail. Vakanssi's admin surfaces used the sanitise-and-hope pattern,
 * so a mistyped sender or notification address was accepted, reported as saved,
 * and then used for real mail at a slightly different address than the one on
 * screen. The Tools test-email screen was the clearest case: it announced
 * success for a message delivered somewhere the administrator never asked for.
 *
 * Two forms of the rule live here. {@see validated()} refuses any change
 * `sanitize_email()` makes, apart from trimming. {@see agreed_or_blank()} is
 * for a request field read through both of WordPress's sanitisers (the apply
 * form, Add Application, the setup wizard, the Tools test email and a job's
 * notification address): it refuses the field when the two disagree, and
 * keeps the cleaned address when both strip the same junk, such as an empty
 * `<>` tag.
 */
final class EmailInput {

	/**
	 * Validate an address, refusing anything sanitisation had to change.
	 *
	 * Leading and trailing whitespace is trimmed before the comparison: a
	 * pasted address with a stray space is a typing artefact, not a different
	 * address, and trimming it changes no delivery target.
	 *
	 * @param mixed $raw Untrusted input (already unslashed by the caller).
	 * @return string|null The address, or null when it is not exactly valid.
	 */
	public static function validated( $raw ) {
		if ( ! is_scalar( $raw ) ) {
			return null;
		}

		$raw   = trim( (string) $raw );
		$clean = sanitize_email( $raw );

		if ( '' === $clean || $clean !== $raw || ! is_email( $clean ) ) {
			return null;
		}

		return $clean;
	}

	/**
	 * Validate an OPTIONAL address: an empty input is allowed and means
	 * "unset", but a non-empty one must be exactly valid.
	 *
	 * Lets a setting be cleared without that reading as a rejected value.
	 *
	 * @param mixed $raw Untrusted input (already unslashed by the caller).
	 * @return string|null '' when blank, the address when valid, null when invalid.
	 */
	public static function validated_or_blank( $raw ) {
		if ( is_scalar( $raw ) && '' === trim( (string) $raw ) ) {
			return '';
		}

		return self::validated( $raw );
	}

	/**
	 * The same rule for a request field read twice, once through each of
	 * WordPress's two sanitisers.
	 *
	 * Both reads are sanitised, so neither is raw input. When they disagree,
	 * sanitising changed what was typed into something that is not just a
	 * cleaned copy of it (an `ñ` dropped, a line break, a `%xx` sequence, a
	 * tag around letters such as `<b>`), so it is refused. Leading and
	 * trailing spaces are trimmed by both, and a tag made only of characters
	 * an address cannot hold (`a<>@example.com`, `a@example.com<>`) is
	 * removed by both, so those agree and the cleaned address is kept.
	 *
	 * @param string $as_text  The field through sanitize_text_field( wp_unslash() ).
	 * @param string $as_email The same field through sanitize_email( wp_unslash() ).
	 * @return string|null '' when blank, the address when valid, null when invalid.
	 */
	public static function agreed_or_blank( $as_text, $as_email ) {
		$as_text  = trim( (string) $as_text );
		$as_email = (string) $as_email;
		if ( '' === $as_text && '' === $as_email ) {
			return '';
		}
		if ( $as_text !== $as_email ) {
			return null;
		}

		return self::validated( $as_email );
	}
}
