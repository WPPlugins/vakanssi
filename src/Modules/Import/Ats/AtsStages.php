<?php
/**
 * Stage guesses for the ATS candidate import.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Ats;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure helpers over stage rows (`id`, `name`, `slug`, `type`, ordered by
 * position, the shape StageService::for_job() returns).
 *
 * The guess uses the same vocabulary as
 * AbstractSource::map_application_status() (new / in process / shortlisted /
 * rejected / hired, matched to open stages by keyword or to the won and lost
 * types), widened for the free-form stage names an ATS export carries
 * ("Phone Screen", "Offer"). A stage of this site with the same name is
 * tried first. Anything else is the first stage; the operator sees every
 * guess on the check step and can change it.
 */
final class AtsStages {

	/**
	 * The stage id to pre-select for one stage value from the file.
	 *
	 * @param string                           $value  Stage value from the file.
	 * @param array<int, array<string, mixed>> $stages Stage rows.
	 * @return int 0 only when there are no stages.
	 */
	public static function guess( $value, array $stages ) {
		$stages = array_values( $stages );
		if ( array() === $stages ) {
			return 0;
		}
		$first = (int) $stages[0]['id'];
		$fold  = self::fold( $value );

		foreach ( $stages as $stage ) {
			if ( '' !== $fold && ( self::fold( (string) $stage['name'] ) === $fold || self::fold( (string) $stage['slug'] ) === $fold ) ) {
				return (int) $stage['id'];
			}
		}

		$flat = str_replace( ' ', '', $fold );
		if ( '' === $flat || in_array( $flat, array( 'new', 'pending', 'publish', 'applied', 'sourced', 'lead' ), true ) ) {
			return $first;
		}
		if ( in_array( $flat, array( 'rejected', 'reject', 'declined', 'disqualified', 'withdrawn' ), true ) ) {
			return self::by_type( $stages, 'lost', $first );
		}
		if ( in_array( $flat, array( 'selected', 'hired' ), true ) ) {
			return self::by_type( $stages, 'won', $first );
		}
		if ( in_array( $flat, array( 'shortlisted', 'shortlist' ), true ) || false !== strpos( $flat, 'interview' ) ) {
			return self::by_keywords( $stages, array( 'shortlist', 'interview' ), $first );
		}
		if ( false !== strpos( $flat, 'offer' ) ) {
			return self::by_keywords( $stages, array( 'offer' ), $first );
		}
		if ( in_array( $flat, array( 'inprocess', 'inprogress', 'progress' ), true ) || false !== strpos( $flat, 'screen' ) || false !== strpos( $flat, 'phone' ) || false !== strpos( $flat, 'review' ) ) {
			return self::by_keywords( $stages, array( 'screen', 'review', 'progress', 'phone' ), $first );
		}

		return $first;
	}

	/**
	 * The stage a disqualified row goes to: the first lost-type stage, or
	 * the first stage when the pipeline has none.
	 *
	 * @param array<int, array<string, mixed>> $stages Stage rows.
	 * @return int
	 */
	public static function lost_stage( array $stages ) {
		$stages = array_values( $stages );

		return array() === $stages ? 0 : self::by_type( $stages, 'lost', (int) $stages[0]['id'] );
	}

	/**
	 * The stage row on a job's pipeline for a stage chosen from the site
	 * template: the same id, else the same slug, else the first of the same
	 * type, else the job's first stage.
	 *
	 * @param int                              $chosen   Template stage id.
	 * @param array<int, array<string, mixed>> $template Template stage rows.
	 * @param array<int, array<string, mixed>> $job      The job's stage rows.
	 * @return array{id: int, type: string}
	 */
	public static function for_job( $chosen, array $template, array $job ) {
		$job = array_values( $job );
		if ( array() === $job ) {
			return array(
				'id'   => 0,
				'type' => 'open',
			);
		}

		$wanted = null;
		foreach ( $template as $stage ) {
			if ( (int) $stage['id'] === (int) $chosen ) {
				$wanted = $stage;
				break;
			}
		}

		$pick = null;
		foreach ( $job as $stage ) {
			if ( (int) $stage['id'] === (int) $chosen ) {
				$pick = $stage;
				break;
			}
		}
		if ( null === $pick && null !== $wanted ) {
			foreach ( $job as $stage ) {
				if ( (string) $stage['slug'] === (string) $wanted['slug'] ) {
					$pick = $stage;
					break;
				}
			}
		}
		if ( null === $pick && null !== $wanted && 'open' !== (string) $wanted['type'] ) {
			foreach ( $job as $stage ) {
				if ( (string) $stage['type'] === (string) $wanted['type'] ) {
					$pick = $stage;
					break;
				}
			}
		}
		if ( null === $pick ) {
			$pick = $job[0];
		}

		return array(
			'id'   => (int) $pick['id'],
			'type' => isset( $pick['type'] ) ? (string) $pick['type'] : 'open',
		);
	}

	/**
	 * A stage value folded for comparison: lower case, separators as single
	 * spaces, trimmed.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function fold( $value ) {
		$value = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $value, 'UTF-8' ) : strtolower( (string) $value );

		return trim( (string) preg_replace( '/[\s_\-]+/u', ' ', $value ) );
	}

	/**
	 * First open stage whose name or slug holds a keyword, keywords in order.
	 *
	 * @param array<int, array<string, mixed>> $stages   Stage rows.
	 * @param string[]                         $keywords Keywords.
	 * @param int                              $fallback Fallback id.
	 * @return int
	 */
	private static function by_keywords( array $stages, array $keywords, $fallback ) {
		foreach ( $keywords as $keyword ) {
			foreach ( $stages as $stage ) {
				if ( 'open' !== (string) $stage['type'] ) {
					continue;
				}
				if ( false !== strpos( strtolower( (string) $stage['name'] . ' ' . (string) $stage['slug'] ), $keyword ) ) {
					return (int) $stage['id'];
				}
			}
		}

		return $fallback;
	}

	/**
	 * First stage of a type.
	 *
	 * @param array<int, array<string, mixed>> $stages   Stage rows.
	 * @param string                           $type     Type.
	 * @param int                              $fallback Fallback id.
	 * @return int
	 */
	private static function by_type( array $stages, $type, $fallback ) {
		foreach ( $stages as $stage ) {
			if ( (string) $stage['type'] === $type ) {
				return (int) $stage['id'];
			}
		}

		return $fallback;
	}
}
