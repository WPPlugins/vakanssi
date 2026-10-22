<?php
/**
 * Map CSV columns to Vakanssi job fields and normalize a row. Pure.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Csv;

use Vakanssi\Modules\Import\Sources\WpJobOpeningsSource;
use Vakanssi\Modules\Jobs\JobFields;
use Vakanssi\Support\VisibleText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The importable field set + header auto-matching + per-row normalization.
 * No WordPress storage calls — turns a raw row into a validated data array and
 * a list of per-row problems; the writer persists it.
 */
final class ColumnMap {

	/**
	 * Canonical field key => lowercase header aliases.
	 *
	 * @var array<string, string[]>
	 */
	private static $aliases = array(
		'title'           => array( 'title', 'job title', 'position', 'role', 'name' ),
		'description'     => array( 'description', 'job description', 'body', 'details', 'summary' ),
		'department'      => array( 'department', 'team', 'category', 'function' ),
		'location'        => array( 'location', 'city', 'place', 'office' ),
		'employment_type' => array( 'employment type', 'type', 'job type', 'contract type' ),
		'salary_min'      => array( 'salary', 'salary min', 'min salary', 'pay' ),
		'salary_max'      => array( 'salary max', 'max salary' ),
		'salary_currency' => array( 'currency' ),
		'salary_unit'     => array( 'salary unit', 'pay period', 'per', 'unit' ),
		'apply_url'       => array( 'apply url', 'application url', 'apply link', 'url' ),
		'remote'          => array( 'remote', 'workplace', 'remote allowed' ),
		'valid_through'   => array( 'expiry', 'expires', 'valid through', 'closing date', 'deadline' ),
	);

	/**
	 * Field key => human label (for the mapping UI dropdown).
	 *
	 * @return array<string, string>
	 */
	public static function fields() {
		return array(
			'title'           => __( 'Job title (required)', 'vakanssi' ),
			'description'     => __( 'Description', 'vakanssi' ),
			'department'      => __( 'Department', 'vakanssi' ),
			'location'        => __( 'Location', 'vakanssi' ),
			'employment_type' => __( 'Employment type', 'vakanssi' ),
			'salary_min'      => __( 'Salary (amount)', 'vakanssi' ),
			'salary_max'      => __( 'Salary (max)', 'vakanssi' ),
			'salary_currency' => __( 'Salary currency', 'vakanssi' ),
			'salary_unit'     => __( 'Salary period', 'vakanssi' ),
			'apply_url'       => __( 'Apply URL or email', 'vakanssi' ),
			'remote'          => __( 'Remote / workplace', 'vakanssi' ),
			'valid_through'   => __( 'Expiry date', 'vakanssi' ),
		);
	}

	/**
	 * @param string[] $headers Header cells.
	 * @return array<int, string> Column index => field key ('' when no match).
	 */
	public static function auto_match( array $headers ) {
		$map  = array();
		$used = array();
		foreach ( $headers as $i => $header ) {
			$norm  = strtolower( trim( (string) $header ) );
			$match = '';
			foreach ( self::$aliases as $field => $aliases ) {
				if ( isset( $used[ $field ] ) ) {
					continue;
				}
				if ( in_array( $norm, $aliases, true ) ) {
					$match          = $field;
					$used[ $field ] = true;
					break;
				}
			}
			$map[ (int) $i ] = $match;
		}
		return $map;
	}

	/**
	 * Normalize one row using a column-index => field map.
	 *
	 * @param string[]           $row Raw row cells.
	 * @param array<int, string> $map Column index => field key.
	 * @return array{data: array<string,mixed>, errors: string[], skip: bool}
	 */
	public static function apply( array $row, array $map ) {
		$raw = array();
		foreach ( $map as $i => $field ) {
			if ( '' === $field ) {
				continue;
			}
			$raw[ $field ] = isset( $row[ $i ] ) ? (string) $row[ $i ] : '';
		}

		$errors = array();
		$title  = isset( $raw['title'] ) ? trim( $raw['title'] ) : '';
		// A value with no visible character counts as blank, see VisibleText.
		if ( ! VisibleText::has_visible( $title ) ) {
			return array(
				'data'   => array(),
				'errors' => array( __( 'Row skipped: no job title.', 'vakanssi' ) ),
				'skip'   => true,
			);
		}

		$data = array(
			'title'         => $title,
			'description'   => isset( $raw['description'] ) ? $raw['description'] : '',
			'department'    => isset( $raw['department'] ) ? trim( $raw['department'] ) : '',
			'location'      => isset( $raw['location'] ) ? trim( $raw['location'] ) : '',
			'employment'    => '',
			'workplace'     => '',
			'apply_url'     => '',
			'valid_through' => '',
			'salary'        => null,
		);

		// Employment type.
		if ( ! empty( $raw['employment_type'] ) ) {
			$code = WpJobOpeningsSource::map_employment_type( $raw['employment_type'] );
			if ( null === $code ) {
				/* translators: %s: the unrecognized employment-type value. */
				$errors[] = sprintf( __( 'Unknown employment type "%s"; left blank.', 'vakanssi' ), trim( $raw['employment_type'] ) );
			} else {
				$data['employment'] = $code;
			}
		}

		// Workplace / remote.
		if ( isset( $raw['remote'] ) && '' !== trim( $raw['remote'] ) ) {
			$data['workplace'] = self::normalize_workplace( $raw['remote'] );
		}

		// Apply URL or email.
		if ( ! empty( $raw['apply_url'] ) ) {
			$apply = trim( $raw['apply_url'] );
			if ( 1 === preg_match( '#^https?://#i', $apply ) ) {
				$data['apply_url'] = $apply;
			} elseif ( is_email( $apply ) ) {
				$data['apply_url'] = 'mailto:' . $apply;
			} else {
				/* translators: %s: the invalid apply value. */
				$errors[] = sprintf( __( 'Invalid apply URL/email "%s"; left blank.', 'vakanssi' ), $apply );
			}
		}

		// Expiry date.
		if ( ! empty( $raw['valid_through'] ) ) {
			$ts = strtotime( trim( $raw['valid_through'] ) );
			if ( false === $ts || $ts <= 0 ) {
				/* translators: %s: the unparseable date value. */
				$errors[] = sprintf( __( 'Unparseable expiry date "%s"; left blank.', 'vakanssi' ), trim( $raw['valid_through'] ) );
			} else {
				$data['valid_through'] = gmdate( 'Y-m-d', $ts );
			}
		}

		// Salary (needs a valid ISO currency, mirroring the WPJM import guard).
		$min = isset( $raw['salary_min'] ) ? trim( $raw['salary_min'] ) : '';
		$max = isset( $raw['salary_max'] ) ? trim( $raw['salary_max'] ) : '';
		if ( '' !== $min || '' !== $max ) {
			$currency = strtoupper( isset( $raw['salary_currency'] ) ? trim( $raw['salary_currency'] ) : '' );
			if ( 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
				$errors[] = __( 'Salary has no valid 3-letter currency; salary left off.', 'vakanssi' );
			} else {
				$unit = strtoupper( isset( $raw['salary_unit'] ) ? trim( $raw['salary_unit'] ) : '' );
				if ( ! in_array( $unit, array( 'HOUR', 'DAY', 'WEEK', 'MONTH', 'YEAR' ), true ) ) {
					$unit = '';
				}

				$amounts = self::parse_amounts( $min, $max, $currency );
				if ( null === $amounts ) {
					$errors[] = sprintf(
						/* translators: %s: the salary value from the CSV. */
						__( 'Salary "%s" is not a number or a range; salary left off.', 'vakanssi' ),
						trim( '' !== $min ? $min : $max )
					);
				} elseif ( 'exact' === $amounts['mode'] && 0.0 === (float) $amounts['min'] ) {
					// "0" means "not disclosed" — storing an exact 0 would publish
					// a phantom "EUR 0" salary on the page and in the schema.
					$errors[] = __( 'Salary is zero, treated as not disclosed; salary left off.', 'vakanssi' );
				} else {
					$data['salary'] = array(
						'mode'     => $amounts['mode'],
						'min'      => $amounts['min'],
						'max'      => $amounts['max'],
						'currency' => $currency,
						'unit'     => $unit,
					);
				}
			}
		}

		return array(
			'data'   => $data,
			'errors' => $errors,
			'skip'   => false,
		);
	}

	/**
	 * Resolve the salary min/max cells into the stored salary model.
	 *
	 * A single "Salary" column holding free text is the common case, and a
	 * range ("50,000-70,000") is ordinary real data — it becomes a real range
	 * rather than the digit-mashed 5000070000 that used to be published. When
	 * both a min and a max column are mapped, each must be its own number.
	 * Anything unusable returns null so the row reports a warning and the job
	 * imports without a salary.
	 *
	 * @param string $min      Raw min/salary cell.
	 * @param string $max      Raw max cell.
	 * @param string $currency ISO 4217 code.
	 * @return array{mode:string, min:string, max:string}|null
	 */
	private static function parse_amounts( $min, $max, $currency ) {
		// Only one cell given: it may itself be a range.
		if ( '' === $max ) {
			return JobFields::parse_salary_amount( $min, $currency );
		}
		if ( '' === $min ) {
			return JobFields::parse_salary_amount( $max, $currency );
		}

		$low  = JobFields::parse_salary_amount( $min, $currency );
		$high = JobFields::parse_salary_amount( $max, $currency );
		if ( null === $low || null === $high || 'exact' !== $low['mode'] || 'exact' !== $high['mode'] ) {
			return null;
		}

		if ( (float) $low['min'] > (float) $high['min'] ) {
			list( $low, $high ) = array( $high, $low );
		}
		if ( $low['min'] === $high['min'] ) {
			return $low;
		}

		return array(
			'mode' => 'range',
			'min'  => $low['min'],
			'max'  => $high['min'],
		);
	}

	/**
	 * @param string $value Raw remote/workplace cell.
	 * @return string onsite|hybrid|remote|''
	 */
	private static function normalize_workplace( $value ) {
		$v = strtolower( trim( $value ) );
		if ( in_array( $v, array( 'remote', 'yes', 'true', '1', 'fully remote' ), true ) ) {
			return 'remote';
		}
		if ( 'hybrid' === $v ) {
			return 'hybrid';
		}
		if ( in_array( $v, array( 'onsite', 'on-site', 'on site', 'office', 'no', 'false', '0' ), true ) ) {
			return 'onsite';
		}
		return '';
	}
}
