<?php
/**
 * Where an applicant came from, read from the link they arrived on.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Intake;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the utm_* campaign tags off the page the applicant applied from and
 * maps utm_source to a stored `source` value.
 *
 * Two inputs, in order of trust. The `vakanssi_landing` field careers.js
 * fills with the browser's own address, because a full-page cache that
 * leaves utm_* out of its cache key serves one visitor's render to the next,
 * and every server-rendered value on that page (the form's
 * `_wp_http_referer` included) then belongs to whoever filled the cache.
 * When that field is missing (no script) or names another site, the
 * referrer the form posted is used instead.
 *
 * Public input never creates a new `source` value: utm_source goes through
 * a fixed list, and anything not on it is stored as `native`. The source
 * filters on the admin screens list the stored values, so a free-text
 * source would let anyone add entries to them.
 */
final class LandingSource {

	/** The hidden apply-form field careers.js fills with location.href. */
	const FIELD = 'vakanssi_landing';

	/** Longest stored utm value, in characters. */
	const MAX_LENGTH = 100;

	/** Bytes of a posted URL that are parsed at all; the tags sit near the start. */
	const MAX_URL_BYTES = 4096;

	/** The campaign tags kept, query key => key in the stored `utm` array. */
	const TAGS = array(
		'utm_source'   => 'source',
		'utm_medium'   => 'medium',
		'utm_campaign' => 'campaign',
	);

	/** utm_source values (lowercase, trimmed) => stored source slug. */
	const SOURCES = array(
		'linkedin'         => 'linkedin',
		'linkedin.com'     => 'linkedin',
		'www.linkedin.com' => 'linkedin',
		'lnkd.in'          => 'linkedin',
		'li'               => 'linkedin',
		'indeed'           => 'indeed',
		'indeed.com'       => 'indeed',
	);

	/**
	 * Resolve the source slug and the campaign tags of one submission.
	 *
	 * @param mixed  $landing   The posted landing URL (unslashed), or anything else when absent.
	 * @param mixed  $referrer  The referrer the form posted, possibly relative.
	 * @param string $home_host The site's own host, from home_url().
	 * @return array{source: string, utm: array<string, string>}
	 */
	public static function resolve( $landing, $referrer, $home_host ) {
		$query = self::same_site_query( $landing, $home_host );
		if ( null === $query ) {
			$query = self::query_of( $referrer );
		}

		$utm = self::tags( (string) $query );

		return array(
			'source' => self::source_for( isset( $utm['source'] ) ? $utm['source'] : '' ),
			'utm'    => $utm,
		);
	}

	/**
	 * The stored source slug for a utm_source value.
	 *
	 * @param string $utm_source Sanitised utm_source.
	 * @return string
	 */
	public static function source_for( $utm_source ) {
		$key = strtolower( trim( (string) $utm_source ) );

		return isset( self::SOURCES[ $key ] ) ? self::SOURCES[ $key ] : 'native';
	}

	/**
	 * The query of the landing URL, when it is an absolute URL on this site.
	 *
	 * @param mixed  $landing   Posted landing URL.
	 * @param string $home_host Site host.
	 * @return string|null Query ('' when it has none), or null to fall back.
	 */
	private static function same_site_query( $landing, $home_host ) {
		if ( ! is_string( $landing ) || '' === $landing || '' === (string) $home_host ) {
			return null;
		}
		$parts = wp_parse_url( substr( $landing, 0, self::MAX_URL_BYTES ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || strtolower( (string) $parts['host'] ) !== strtolower( (string) $home_host ) ) {
			return null;
		}

		return isset( $parts['query'] ) ? (string) $parts['query'] : '';
	}

	/**
	 * The query of a URL that may be relative.
	 *
	 * @param mixed $url URL.
	 * @return string
	 */
	private static function query_of( $url ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}
		$query = wp_parse_url( substr( $url, 0, self::MAX_URL_BYTES ), PHP_URL_QUERY );

		return is_string( $query ) ? $query : '';
	}

	/**
	 * The campaign tags in a query string, sanitised; empty ones left out.
	 *
	 * @param string $query Query string.
	 * @return array<string, string>
	 */
	private static function tags( $query ) {
		$args = array();
		if ( '' !== $query ) {
			parse_str( $query, $args );
		}

		$utm = array();
		foreach ( self::TAGS as $param => $key ) {
			$value = isset( $args[ $param ] ) && is_string( $args[ $param ] ) ? self::clean( $args[ $param ] ) : '';
			if ( '' !== $value ) {
				$utm[ $key ] = $value;
			}
		}

		return $utm;
	}

	/**
	 * One tag value: plain text, no NUL bytes, at most MAX_LENGTH characters.
	 *
	 * @param string $value Decoded value.
	 * @return string
	 */
	private static function clean( $value ) {
		$value = str_replace( "\0", '', sanitize_text_field( $value ) );
		// Invalid UTF-8 is dropped whole: the `u` patterns below would fail
		// on it, and a cut through a stray byte stores a broken string.
		if ( 1 !== preg_match( '//u', $value ) ) {
			return '';
		}
		if ( 1 === preg_match( '/^.{' . self::MAX_LENGTH . '}/us', $value, $m ) ) {
			$value = trim( $m[0] );
		}

		return $value;
	}
}
