<?php
/**
 * Batched CSV job import over parsed rows.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Csv;

use Vakanssi\Modules\Import\ImportLog;
use Vakanssi\Modules\Import\Sources\AbstractSource;
use Vakanssi\Modules\Jobs\JobFields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Processes a slice of parsed rows per call: normalizes each with ColumnMap,
 * creates a job with CsvJobWriter, and logs per-row results.
 */
final class CsvImportRunner {

	const SOURCE_KEY = 'csv';

	/**
	 * @param array<int,string[]> $rows          All parsed data rows.
	 * @param array<int,string>   $map           Column index => field key.
	 * @param bool                $publish       Publish created jobs.
	 * @param int                 $cursor        Row index to start at.
	 * @param int                 $batch         Rows to process this call.
	 * @param bool                $skip_existing Skip rows matching an existing job.
	 * @param int[]               $lines         Row index => original file line
	 *                                           (CsvParser::parse()['lines']);
	 *                                           without it, log lines assume no
	 *                                           blank/multiline records and drift.
	 * @return array{cursor:int, created:int, skipped:int, done:bool}
	 */
	public function run_batch( array $rows, array $map, $publish, $cursor, $batch = 25, $skip_existing = false, array $lines = array() ) {
		$total        = count( $rows );
		$cursor       = max( 0, (int) $cursor );
		$batch        = max( 1, (int) $batch );
		$created      = 0;
		$skipped      = 0;
		$country_gaps = 0;

		$log    = new ImportLog( self::SOURCE_KEY );
		$writer = new CsvJobWriter();

		$end = min( $total, $cursor + $batch );
		for ( $i = $cursor; $i < $end; $i++ ) {
			$line = isset( $lines[ $i ] ) ? (int) $lines[ $i ] : (int) $i + 2; // Real file line when known; else header-is-line-1 estimate.
			$out  = ColumnMap::apply( $rows[ $i ], $map );

			if ( $out['skip'] ) {
				++$skipped;
				/* translators: %d: CSV line number. */
				$log->add( sprintf( __( 'Line %d skipped: no job title.', 'vakanssi' ), $line ) );
				continue;
			}

			// Create-only import: an identical re-run used to silently double
			// the job board. Report every match; skip it when asked to.
			$duplicate = $writer->existing_job_id( $out['data']['title'], $out['data']['location'] );
			if ( $duplicate > 0 ) {
				if ( $skip_existing ) {
					++$skipped;
					$log->add(
						sprintf(
							/* translators: 1: CSV line number, 2: job title, 3: existing job id. */
							__( 'Line %1$d skipped: "%2$s" already exists (job %3$d).', 'vakanssi' ),
							$line,
							$out['data']['title'],
							$duplicate
						)
					);
					continue;
				}
				$log->add(
					sprintf(
						/* translators: 1: CSV line number, 2: job title, 3: existing job id. */
						__( 'Line %1$d: a job titled "%2$s" already exists (job %3$d); a duplicate was created.', 'vakanssi' ),
						$line,
						$out['data']['title'],
						$duplicate
					)
				);
			}

			$id = $writer->create( $out['data'], (bool) $publish );
			if ( $id <= 0 ) {
				++$skipped;
				/* translators: %d: CSV line number. */
				$log->add( sprintf( __( 'Line %d failed to import.', 'vakanssi' ), $line ) );
				continue;
			}

			++$created;
			/* translators: 1: CSV line number, 2: job title, 3: new job id. */
			$log->add( sprintf( __( 'Line %1$d: "%2$s" imported (job %3$d).', 'vakanssi' ), $line, $out['data']['title'], $id ) );

			// The competitor sources warn when a location resolves no country
			// (Google for Jobs withholds the whole schema without one); the CSV
			// path was silent. Same heads-up, once per batch. Only for a
			// location that was stored: one that cannot be a term ("???") is
			// skipped (and logged below), so the job has no location at all.
			if ( '' !== (string) get_post_meta( $id, JobFields::META_DISPLAY_LABEL, true ) && '' === (string) get_post_meta( $id, JobFields::META_COUNTRY, true ) ) {
				++$country_gaps;
				if ( 1 === $country_gaps ) {
					$log->add(
						__( 'Heads up: some imported jobs have a location that does not name a country, so no country code was set. Google for Jobs needs one; open each job and set the country (or, for remote jobs, the eligible countries).', 'vakanssi' )
					);
				}
			}
			// Not `$skipped`: that is the batch's count of skipped rows.
			foreach ( $writer->skipped_terms() as $skipped_term ) {
				/* translators: 1: CSV line number, 2: warning message. */
				$log->add( sprintf( __( 'Line %1$d: %2$s', 'vakanssi' ), $line, AbstractSource::skipped_term_message( $skipped_term['taxonomy'], $skipped_term['name'] ) ) );
			}
			foreach ( $out['errors'] as $err ) {
				/* translators: 1: CSV line number, 2: warning message. */
				$log->add( sprintf( __( 'Line %1$d: %2$s', 'vakanssi' ), $line, $err ) );
			}
		}

		$log->flush();

		return array(
			'cursor'  => $end,
			'created' => $created,
			'skipped' => $skipped,
			'done'    => $end >= $total,
		);
	}
}
