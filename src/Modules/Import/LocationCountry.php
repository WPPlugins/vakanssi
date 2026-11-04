<?php
/**
 * Free-text location -> ISO 3166-1 alpha-2 country code.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import;

use Vakanssi\Modules\Jobs\JobFields;
use Vakanssi\Support\Iso;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves the country a free-text job location names, for imports.
 *
 * Competitor plugins store the job location as one free-text string
 * ("Helsinki, Finland", "Berlin", "Remote"), while Google for Jobs needs a
 * country code — without one the whole JobPosting schema is withheld, so every
 * imported job used to be ineligible.
 *
 * This resolver is deliberately CONSERVATIVE: a wrong country is worse than no
 * country, because it ships incorrect structured data to Google under the
 * employer's name. It therefore matches only a comma-separated segment that
 * *is* a country name (or a well-known alias of one), never a substring, never
 * a city, and never a bare two-letter code — "Springfield, IL" means Illinois
 * far more often than Israel. Anything it cannot resolve is left for the admin
 * to fill in, which the importer reports.
 */
final class LocationCountry {

	/**
	 * Common names people write that are not the ISO short name.
	 *
	 * Keys are already normalized (lowercase, punctuation removed).
	 *
	 * @var array<string, string>
	 */
	const ALIASES = array(
		'usa'                      => 'US',
		'us'                       => 'US',
		'u s a'                    => 'US',
		'u s'                      => 'US',
		'united states of america' => 'US',
		'america'                  => 'US',
		'uk'                       => 'GB',
		'u k'                      => 'GB',
		'great britain'            => 'GB',
		'britain'                  => 'GB',
		'england'                  => 'GB',
		'scotland'                 => 'GB',
		'wales'                    => 'GB',
		'northern ireland'         => 'GB',
		'holland'                  => 'NL',
		'the netherlands'          => 'NL',
		'czech republic'           => 'CZ',
		'uae'                      => 'AE',
		'u a e'                    => 'AE',
		'republic of ireland'      => 'IE',
		'south korea'              => 'KR',
		'republic of korea'        => 'KR',
		'russian federation'       => 'RU',
		'deutschland'              => 'DE',
		'suomi'                    => 'FI',
		'sverige'                  => 'SE',
		'espana'                   => 'ES',
	);

	/**
	 * Country names that are more often something else in a job location.
	 *
	 * "Atlanta, Georgia" is the US state far more often than the country, and
	 * guessing GE there would publish wrong structured data. Deny-listed names
	 * are never resolved; the admin sets the country by hand.
	 *
	 * @var string[]
	 */
	const AMBIGUOUS = array( 'georgia', 'jersey' );

	/**
	 * Resolve the country code a free-text location names.
	 *
	 * @param string $location Free-text location (e.g. "Helsinki, Finland").
	 * @return string ISO 3166-1 alpha-2 code, or '' when not confidently known.
	 */
	public static function resolve( $location ) {
		$location = trim( (string) $location );
		if ( '' === $location ) {
			return '';
		}

		$lookup = self::lookup();

		// Try the trailing segment first ("Helsinki, Finland"), then earlier
		// ones, then the whole string ("Finland"). Only whole segments count,
		// so "Finlandia Hall" and "Chinatown" match nothing.
		$segments   = array_map( 'trim', explode( ',', $location ) );
		$candidates = array_reverse( $segments );
		array_push( $candidates, $location );

		foreach ( $candidates as $candidate ) {
			$key = self::normalize( $candidate );
			if ( '' === $key || in_array( $key, self::AMBIGUOUS, true ) ) {
				continue;
			}
			if ( isset( $lookup[ $key ] ) ) {
				return $lookup[ $key ];
			}
		}

		return '';
	}

	/**
	 * Resolve the first of several location texts that names a country and
	 * store it as the job's country meta.
	 *
	 * @param int      $job_id Vakanssi job id.
	 * @param string[] $texts  Candidate location texts (free text or term names).
	 * @return string The code stored, or '' when nothing was confidently resolved.
	 */
	public static function apply( $job_id, array $texts ) {
		foreach ( $texts as $text ) {
			$code = self::resolve( $text );
			if ( '' !== $code ) {
				update_post_meta( (int) $job_id, JobFields::META_COUNTRY, $code );
				return $code;
			}
		}

		return '';
	}

	/**
	 * Normalized country name (and alias) => ISO code.
	 *
	 * @return array<string, string>
	 */
	private static function lookup() {
		static $lookup = null;
		if ( null !== $lookup ) {
			return $lookup;
		}

		$lookup = array();
		// English names: imported locations are matched as written, in English, whatever the site's language.
		foreach ( Iso::english_countries() as $code => $name ) {
			$key = self::normalize( $name );
			if ( '' !== $key ) {
				$lookup[ $key ] = $code;
			}
		}

		// Aliases win over any ISO short name that normalizes the same way.
		foreach ( self::ALIASES as $key => $code ) {
			$lookup[ $key ] = $code;
		}

		return $lookup;
	}

	/**
	 * Lowercase, drop accents and punctuation, collapse whitespace.
	 *
	 * @param string $value Raw text.
	 * @return string
	 */
	private static function normalize( $value ) {
		$value = strtolower( trim( (string) $value ) );

		// Fold the accented characters that appear in ISO country names so
		// "Åland Islands" and "Aland Islands" resolve alike.
		$value = strtr(
			$value,
			array(
				'å' => 'a',
				'ä' => 'a',
				'á' => 'a',
				'à' => 'a',
				'â' => 'a',
				'ã' => 'a',
				'ö' => 'o',
				'ó' => 'o',
				'ô' => 'o',
				'õ' => 'o',
				'ø' => 'o',
				'é' => 'e',
				'è' => 'e',
				'ê' => 'e',
				'í' => 'i',
				'î' => 'i',
				'ú' => 'u',
				'ü' => 'u',
				'ñ' => 'n',
				'ç' => 'c',
			)
		);

		$value = preg_replace( '/[^a-z0-9]+/', ' ', $value );

		return trim( preg_replace( '/\s+/', ' ', (string) $value ) );
	}
}
