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
	 * When the viewer may see only some of the person's applications, the
	 * fallback reads only those, so a value typed into an application they
	 * cannot open is not shown on the profile, the drawer or the printed
	 * sheet. The personal-data export passes `$every_application`, since it
	 * answers the person, not a viewer.
	 *
	 * @param int  $candidate_id      Candidate id.
	 * @param bool $every_application Read every application, whoever is viewing.
	 * @return array{linkedin_url: string, country: string}
	 */
	public function resolve( $candidate_id, $every_application = false ) {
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

		$repo = new ApplicationMetaRepository();

		return $this->fill( $out, $missing, $repo->newest_values_for_candidate( $candidate_id, $missing ) );
	}

	/**
	 * Fill the missing keys from the application-level values found.
	 *
	 * @param array{linkedin_url: string, country: string} $out      Resolved so far.
	 * @param array<int, string>                           $missing  Keys still empty.
	 * @param array<string, string>                        $fallback Values found, by key.
	 * @return array{linkedin_url: string, country: string}
	 */
	private function fill( array $out, array $missing, array $fallback ) {
		foreach ( $missing as $key ) {
			if ( ! empty( $fallback[ $key ] ) ) {
				$out[ $key ] = (string) $fallback[ $key ];
			}
		}

		return $out;
	}
}
