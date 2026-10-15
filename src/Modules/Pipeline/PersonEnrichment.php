<?php
/**
 * Person-level enrichment resolution (LinkedIn / Country).
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Database\Repositories\ApplicationMetaRepository;
use Vakanssi\Database\Repositories\CandidateRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves a person's LinkedIn URL + country for DISPLAY. The canonical store is
 * `candidates.meta`; if a key is unset there, it falls back to the newest
 * application's legacy `application_meta` value so data captured before the
 * person-level unification still shows without a migration. Writes go through
 * {@see CandidateContactService} to the candidate; this class only reads.
 */
final class PersonEnrichment {

	/**
	 * Resolve linkedin_url + country for a candidate.
	 *
	 * @param int $candidate_id Candidate id.
	 * @return array{linkedin_url: string, country: string}
	 */
	public function resolve( $candidate_id ) {
		$candidate_id = (int) $candidate_id;
		$meta         = ( new CandidateRepository() )->get_meta( $candidate_id );

		$out = array(
			'linkedin_url' => (string) ( $meta['linkedin_url'] ?? '' ),
			'country'      => (string) ( $meta['country'] ?? '' ),
		);

		if ( '' !== $out['linkedin_url'] && '' !== $out['country'] ) {
			return $out;
		}

		// Fallback: newest application-level value per missing key. One batched
		// query — this used to be one all_for() per application of the candidate,
		// which made the drawer cost 300+ queries for a frequent re-applicant.
		$missing = array();
		foreach ( array( 'linkedin_url', 'country' ) as $key ) {
			if ( '' === $out[ $key ] ) {
				$missing[] = $key;
			}
		}

		$fallback = ( new ApplicationMetaRepository() )->newest_values_for_candidate( $candidate_id, $missing );
		foreach ( $missing as $key ) {
			if ( ! empty( $fallback[ $key ] ) ) {
				$out[ $key ] = (string) $fallback[ $key ];
			}
		}

		return $out;
	}
}
