<?php
/**
 * Input-sanitisation helpers.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thin, typed wrappers around WordPress sanitisers.
 *
 * Centralising sanitisation keeps the "sanitise on input, escape on output" rule
 * consistent and adds recursive helpers WP core does not provide. Output escaping
 * stays at the point of output (esc_html/esc_attr/etc.).
 */
class Sanitizer {

	/**
	 * Sanitise a single-line string.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function text( $value ) {
		return sanitize_text_field( wp_unslash( (string) $value ) );
	}

	/**
	 * Remove NUL bytes from a string that is about to be stored or mailed.
	 *
	 * `sanitize_text_field()` keeps a NUL. PHP 8 then throws from `mail()` when
	 * that byte reaches the message, which is how a crafted first name aborted
	 * the confirmation email after the application had already been saved.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function without_null_bytes( $value ) {
		return str_replace( "\0", '', (string) $value );
	}

	/**
	 * Sanitise a multi-line string, preserving line breaks.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function textarea( $value ) {
		return sanitize_textarea_field( wp_unslash( (string) $value ) );
	}

	/**
	 * Sanitise an email address (empty string when invalid).
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function email( $value ) {
		return sanitize_email( wp_unslash( (string) $value ) );
	}

	/**
	 * Sanitise a lowercase key (a–z, 0–9, _, -).
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function key( $value ) {
		return sanitize_key( (string) $value );
	}

	/**
	 * Cast to a non-negative integer.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	public static function absint( $value ) {
		return absint( $value );
	}

	/**
	 * Cast to a strict boolean.
	 *
	 * @param mixed $value Raw value.
	 * @return bool
	 */
	public static function boolean( $value ) {
		return (bool) rest_sanitize_boolean( $value );
	}

	/**
	 * Recursively sanitise an array with a per-leaf callback.
	 *
	 * @param mixed    $value    Raw value (array or scalar).
	 * @param callable $callback Leaf sanitiser. Defaults to {@see text()}.
	 * @return mixed
	 */
	public static function deep( $value, $callback = null ) {
		$callback = $callback ? $callback : array( __CLASS__, 'text' );

		if ( is_array( $value ) ) {
			return array_map(
				static function ( $item ) use ( $callback ) {
					return self::deep( $item, $callback );
				},
				$value
			);
		}

		return call_user_func( $callback, $value );
	}
}
