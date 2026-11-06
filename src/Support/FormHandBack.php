<?php
/**
 * Hand a refused staff form back filled in, across the POST handler's redirect.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps what someone typed into a refused admin form for the screen the
 * redirect lands on.
 *
 * The typed values are a real person's name, email and phone, so they never
 * go in the URL (browser history, referrers, access logs): they wait in a
 * transient and the redirect carries a one-shot token plus its own nonce.
 * Every form that hands typed values back goes through this one class
 * (tests/Unit/FormHandBackParticipantsTest.php catches the usual shapes of a
 * form keeping its own: an `hp_retry` link argument, or a transient key built
 * from a token; it is a tripwire, not a proof), because the two copies
 * drifted: one kept a row per refusal, which
 * left typed candidate details in wp_options until WordPress's daily
 * expired-transient cleanup.
 *
 * The rules, for every form:
 *  - One kept submission per user per form (per site on multisite, as
 *    transients are): a newer refusal replaces the older one.
 *  - Read once: the redirect's token and nonce must match, then it is
 *    deleted, so a reload or a copied link shows an empty form.
 *  - A link with another token (an older refusal's redirect landing late)
 *    reads nothing and leaves the kept one for its own redirect.
 *  - Opened without a link, the form deletes what is kept, unread, so an
 *    abandoned refusal does not wait 10 minutes.
 *  - An invalid UTF-8 sequence in a value becomes U+FFFD, so the database
 *    never refuses the whole row and loses every other field.
 */
final class FormHandBack {

	/**
	 * Query argument that carries the token.
	 */
	const TOKEN_ARG = 'hp_retry';

	/**
	 * Transient name before the user id, e.g. `vakanssi_add_application`.
	 *
	 * @var string
	 */
	private $name;

	/**
	 * Nonce action of the redirect link.
	 *
	 * @var string
	 */
	private $nonce_action;

	/**
	 * Constructor.
	 *
	 * @param string $name         Transient name before the user id.
	 * @param string $nonce_action Nonce action of the redirect link.
	 */
	public function __construct( $name, $nonce_action ) {
		$this->name         = (string) $name;
		$this->nonce_action = (string) $nonce_action;
	}

	/**
	 * Keep a refused submission for the current user, replacing any earlier
	 * one, and return the query arguments the redirect must carry.
	 *
	 * @param array<string, mixed> $kept What the form needs to come back (its
	 *                                   values, the field or errors to mark).
	 * @return array<string, string> The token and its nonce, for add_query_arg().
	 */
	public function keep( array $kept ) {
		$token         = wp_generate_password( 12, false, false );
		$kept          = map_deep( $kept, array( __CLASS__, 'valid_utf8' ) );
		$kept['token'] = $token;
		set_transient( $this->key(), $kept, 10 * MINUTE_IN_SECONDS );

		return array(
			self::TOKEN_ARG => $token,
			'_wpnonce'      => wp_create_nonce( $this->nonce_action ),
		);
	}

	/**
	 * Return and delete the current user's kept submission when this
	 * request's link names it; null when there is nothing to hand back.
	 *
	 * @param bool $wanted Whether the screen asks for one. False deletes it unread.
	 * @return array<string, mixed>|null What keep() was given.
	 */
	public function take( $wanted = true ) {
		$kept = get_transient( $this->key() );
		if ( false === $kept ) {
			return null;
		}

		$token = $wanted ? $this->link_token() : '';
		$mine  = is_array( $kept ) && isset( $kept['token'] ) ? (string) $kept['token'] : '';
		if ( '' !== $token && '' !== $mine && ! hash_equals( $mine, $token ) ) {
			return null; // Another refusal's link: leave this one for its own.
		}
		delete_transient( $this->key() );
		if ( '' === $token || '' === $mine ) {
			return null;
		}
		unset( $kept['token'] );

		return $kept;
	}

	/**
	 * Whether this request follows a hand-back link (its token and nonce),
	 * kept or not. Lets a screen say the entry is gone rather than show an
	 * empty form with no word on why.
	 *
	 * @return bool
	 */
	public function link_followed() {
		return '' !== $this->link_token();
	}

	/**
	 * A value with each invalid UTF-8 sequence replaced by U+FFFD, and a
	 * valid one unchanged; anything not a string as it is.
	 *
	 * @param mixed $value A kept value.
	 * @return mixed
	 */
	public static function valid_utf8( $value ) {
		if ( ! is_string( $value ) ) {
			return $value;
		}

		return htmlspecialchars_decode( htmlspecialchars( $value, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' ), ENT_NOQUOTES );
	}

	/**
	 * Transient key: this form, this user.
	 *
	 * @return string
	 */
	private function key() {
		return $this->name . '_' . get_current_user_id();
	}

	/**
	 * The token this request's link carries, or '' without one or its nonce.
	 *
	 * @return string
	 */
	private function link_token() {
		$retry_nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$retry_valid = wp_verify_nonce( $retry_nonce, $this->nonce_action );
		if ( ! $retry_valid ) {
			return '';
		}

		// sanitize_text_field() keeps case (sanitize_key() would lowercase a
		// mixed-case token, which then never matches); the allowlist then
		// narrows it to the token's own alphabet and length.
		$raw = isset( $_GET[ self::TOKEN_ARG ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::TOKEN_ARG ] ) ) : '';

		return substr( (string) preg_replace( '/[^A-Za-z0-9]/', '', $raw ), 0, 12 );
	}
}
