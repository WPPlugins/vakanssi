<?php
/**
 * Anti-spam (CAPTCHA provider) settings value object.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Intake\Spam;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalises the pluggable anti-spam settings: the selected provider id plus
 * each provider's own config slice. The `normalize()`/`defaults()` half is
 * WordPress-free so it is unit-testable; `current()`/`for_provider()` read the
 * WP option. Deliberately generic — provider-specific keys are cast to string
 * but never special-cased here; each provider sanitizes its own slice via
 * {@see SpamProvider::sanitize_settings()}.
 */
final class AntispamSettings {

	const OPTION = 'vakanssi_antispam';

	/**
	 * Default settings.
	 *
	 * @return array{provider:string}
	 */
	public static function defaults() {
		return array(
			'provider'  => 'none',
			// Whether a CAPTCHA provider outage lets submissions through (true =
			// fail open, default) or blocks them (false = fail closed).
			'fail_open' => true,
		);
	}

	/**
	 * Normalise raw settings into the canonical shape.
	 *
	 * @param array<string, mixed> $input Raw settings.
	 * @return array<string, mixed>
	 */
	public static function normalize( array $input ) {
		$defaults = self::defaults();

		$provider = isset( $input['provider'] ) && is_string( $input['provider'] ) && '' !== $input['provider']
			? $input['provider']
			: $defaults['provider'];

		$out = array(
			'provider'  => $provider,
			'fail_open' => array_key_exists( 'fail_open', $input ) ? (bool) $input['fail_open'] : $defaults['fail_open'],
		);

		foreach ( $input as $key => $value ) {
			if ( 'provider' === $key || 'fail_open' === $key || ! is_array( $value ) ) {
				continue;
			}

			$slice = array();
			foreach ( $value as $sub_key => $sub_value ) {
				// Scalars only. A stored option can hold anything (a restored
				// backup, a direct database write, an option filter), and
				// casting an object here would run its __toString() on the
				// front end, where an exception would end the request with
				// whatever that object's message carries.
				if ( ! is_scalar( $sub_value ) ) {
					continue;
				}
				$slice[ (string) $sub_key ] = (string) $sub_value;
			}

			$out[ $key ] = $slice;
		}

		return $out;
	}

	/**
	 * The active settings (stored option, normalised).
	 *
	 * @return array<string, mixed>
	 */
	public static function current() {
		// The stored row can be anything: a restored backup, a direct database
		// write, an option filter. normalize() takes an array.
		$stored = get_option( self::OPTION, array() );

		return self::normalize( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * The settings slice for one provider.
	 *
	 * @param string $id Provider id.
	 * @return array<string, string>
	 */
	public static function for_provider( $id ) {
		$all = self::current();

		return ( isset( $all[ $id ] ) && is_array( $all[ $id ] ) ) ? $all[ $id ] : array();
	}

	/**
	 * Where the result of the last "Test these keys" round trip is recorded.
	 *
	 * Deliberately a SEPARATE option rather than a slice of {@see OPTION}:
	 * {@see self::normalize()} rebuilds its output from `$input`, skips nested
	 * arrays and casts every remaining sub-value to `(string)`, so a structured
	 * verification record stored alongside the keys would be flattened or
	 * dropped on the next save.
	 */
	const VERIFIED_OPTION = 'vakanssi_antispam_verified';

	/**
	 * A stable, non-reversible fingerprint of a provider's key pair.
	 *
	 * Recorded with a verification so the badge can tell "these are the keys I
	 * tested" from "the keys were edited since". Keyed on `wp_salt()` and never
	 * stored alongside the values themselves — the secret must not gain a second
	 * home in the options table.
	 *
	 * @param string $id Provider id.
	 * @return string Fingerprint, or '' when the provider has no keys.
	 */
	public static function key_fingerprint( $id ) {
		$keys = self::for_provider( $id );
		$site = isset( $keys['site'] ) ? (string) $keys['site'] : '';
		$sec  = isset( $keys['secret'] ) ? (string) $keys['secret'] : '';

		if ( '' === $site && '' === $sec ) {
			return '';
		}

		return hash_hmac( 'sha256', $site . '|' . $sec, wp_salt() );
	}

	/**
	 * The recorded verification for a provider, or null when never tested.
	 *
	 * Carries `stale => true` when the stored fingerprint no longer matches the
	 * current keys, so callers report "keys changed since the last test" instead
	 * of a green badge that is no longer true.
	 *
	 * @param string $id Provider id.
	 * @return array{ok:bool, at:int, error:string, stale:bool}|null
	 */
	public static function verification( $id ) {
		$all = get_option( self::VERIFIED_OPTION, array() );
		if ( ! is_array( $all ) || ! isset( $all[ $id ] ) || ! is_array( $all[ $id ] ) ) {
			return null;
		}

		$row = $all[ $id ];

		return array(
			'ok'    => ! empty( $row['ok'] ),
			'at'    => isset( $row['at'] ) ? (int) $row['at'] : 0,
			'error' => isset( $row['error'] ) ? (string) $row['error'] : '',
			'stale' => ( isset( $row['fingerprint'] ) ? (string) $row['fingerprint'] : '' ) !== self::key_fingerprint( $id ),
		);
	}

	/**
	 * The one-line "is this actually protecting my form?" state for a provider.
	 *
	 * Single owner for that sentence: the settings screen renders it on load,
	 * and the key test returns it as JSON so the card can update in place. Two
	 * copies would drift, and this is the line an operator trusts.
	 *
	 * @param string $id         Provider id.
	 * @param bool   $configured Whether both keys are present.
	 * @param bool   $is_active  Whether this is the selected provider.
	 * @return array{text:string, class:string}
	 */
	public static function status_line( $id, $configured, $is_active ) {
		if ( ! $configured ) {
			return array(
				'text'  => __( 'Not set up. Enter both keys below.', 'vakanssi' ),
				'class' => 'is-off',
			);
		}

		if ( ! $is_active ) {
			return array(
				'text'  => __( 'Keys saved, but this provider is not the one selected above, so it is not running.', 'vakanssi' ),
				'class' => 'is-idle',
			);
		}

		$check = self::verification( $id );

		if ( null === $check ) {
			return array(
				'text'  => __( 'Active on your application form. Not tested yet.', 'vakanssi' ),
				'class' => 'is-idle',
			);
		}

		if ( $check['stale'] ) {
			return array(
				'text'  => __( 'Active, but the keys have changed since the last test. Test them again.', 'vakanssi' ),
				'class' => 'is-warn',
			);
		}

		if ( $check['ok'] ) {
			return array(
				'text'  => sprintf(
					/* translators: %s: human-readable time difference, e.g. "5 mins". */
					__( 'Active and verified. Keys last confirmed working %s ago.', 'vakanssi' ),
					human_time_diff( $check['at'] )
				),
				'class' => 'is-ok',
			);
		}

		return array(
			'text'  => sprintf(
				/* translators: %s: reason the last key test failed. */
				__( 'Last test failed: %s', 'vakanssi' ),
				$check['error']
			),
			'class' => 'is-bad',
		);
	}

	/**
	 * Record the outcome of a verification round trip.
	 *
	 * @param string $id    Provider id.
	 * @param bool   $ok    Whether the provider accepted the token.
	 * @param string $error Operator-facing failure reason ('' on success).
	 * @return void
	 */
	public static function record_verification( $id, $ok, $error = '' ) {
		$all = get_option( self::VERIFIED_OPTION, array() );
		$all = is_array( $all ) ? $all : array();

		$all[ $id ] = array(
			'ok'          => (bool) $ok,
			'at'          => time(),
			'error'       => (string) $error,
			'fingerprint' => self::key_fingerprint( $id ),
		);

		update_option( self::VERIFIED_OPTION, $all, false );
	}
}
