<?php
/**
 * Parse an uploaded CSV into headers + rows. Pure (no WordPress calls).
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Csv;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns raw CSV text into a normalized header row and data rows. Handles a
 * UTF-8 BOM, non-UTF-8 encodings, comma/semicolon/tab delimiters, quoted
 * fields, and ragged rows. Bounded by a row cap.
 */
final class CsvParser {

	/**
	 * @param string $content  Raw file contents.
	 * @param int    $max_rows Maximum data rows to keep.
	 * @return array{headers: string[], rows: array<int,string[]>, lines: int[], truncated: bool, error: string}
	 */
	public static function parse( $content, $max_rows = 2000 ) {
		$empty = array(
			'headers'   => array(),
			'rows'      => array(),
			'lines'     => array(),
			'truncated' => false,
			'error'     => '',
		);

		$content = (string) $content;

		// Strip a UTF-8 BOM.
		if ( 0 === strncmp( $content, "\xEF\xBB\xBF", 3 ) ) {
			$content = substr( $content, 3 );
		}

		// Normalize to UTF-8 when the bytes are not already valid UTF-8.
		if ( function_exists( 'mb_detect_encoding' ) && ! mb_detect_encoding( $content, 'UTF-8', true ) ) {
			$converted = function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $content, 'UTF-8', 'Windows-1252' ) : $content;
			$content   = false !== $converted ? $converted : $content;
		}

		$content = str_replace( array( "\r\n", "\r" ), "\n", $content );
		if ( '' === trim( $content ) ) {
			$empty['error'] = 'The file is empty.';
			return $empty;
		}

		$delimiter = self::detect_delimiter( $content );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://temp stream; PHP may spill it to its own temp file above 2 MB; the plugin writes no path.
		$handle = fopen( 'php://temp', 'r+' );
		if ( false === $handle ) {
			$empty['error'] = 'Could not read the file.';
			return $empty;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- php://temp stream; PHP may spill it to its own temp file above 2 MB; the plugin writes no path.
		fwrite( $handle, $content );
		rewind( $handle );

		$headers   = null;
		$rows      = array();
		$lines     = array();
		$truncated = false;
		$width     = 0;
		$line_no   = 0;

		// Explicit $escape avoids the PHP 8.4+ deprecation for relying on its default.
		// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- standard fgetcsv pattern.
		while ( false !== ( $row = fgetcsv( $handle, 0, $delimiter, '"', '' ) ) ) {
			// Each record starts on the next file line and spans one line plus
			// any newlines inside quoted cells — tracked so a kept row can be
			// reported at its REAL file line ("Line N" in the import log used
			// to drift once blank lines were skipped).
			$record_line = $line_no + 1;
			$span        = 1;
			foreach ( $row as $cell ) {
				if ( is_string( $cell ) ) {
					$span += substr_count( $cell, "\n" );
				}
			}
			$line_no += $span;

			// fgetcsv yields array(null) for a blank line — skip.
			if ( array( null ) === $row || ( 1 === count( $row ) && ( null === $row[0] || '' === trim( (string) $row[0] ) ) && null === $headers ) ) {
				continue;
			}
			$row = array_map(
				static function ( $v ) {
					return null === $v ? '' : trim( (string) $v );
				},
				$row
			);

			if ( null === $headers ) {
				$headers = $row;
				$width   = count( $headers );
				continue;
			}

			// Skip a data row that is entirely empty/whitespace (every cell
			// trims to ''), e.g. a stray blank line between data rows. A row
			// with real values plus legitimately-empty trailing cells is not
			// touched here — array_filter only removes '' entries.
			if ( array() === array_filter(
				$row,
				static function ( $cell ) {
					return '' !== $cell;
				}
			) ) {
				continue;
			}

			if ( count( $rows ) >= $max_rows ) {
				$truncated = true;
				break;
			}

			// Pad or trim to the header width.
			$row     = array_slice( array_pad( $row, $width, '' ), 0, $width );
			$rows[]  = array_values( $row );
			$lines[] = $record_line;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://temp stream; PHP may spill it to its own temp file above 2 MB; the plugin writes no path.
		fclose( $handle );

		if ( null === $headers || array() === $headers ) {
			$empty['error'] = 'No header row was found.';
			return $empty;
		}
		if ( array() === $rows ) {
			$empty['headers'] = $headers;
			$empty['error']   = 'The file has a header but no data rows.';
			return $empty;
		}

		return array(
			'headers'   => $headers,
			'rows'      => $rows,
			'lines'     => $lines,
			'truncated' => $truncated,
			'error'     => '',
		);
	}

	/**
	 * Pick the delimiter that most consistently splits the first lines into
	 * the same multi-column shape. Quote-aware: each candidate is scored by
	 * actually parsing the line with str_getcsv() rather than counting raw
	 * bytes, so a delimiter character that only appears inside a quoted
	 * field (e.g. a comma inside "Remote, negotiable") cannot out-score the
	 * real delimiter.
	 *
	 * Public so the ATS candidate import, which converts and stores the
	 * file itself rather than parsing it whole, sniffs with the same rule.
	 *
	 * @param string $content Normalized (\n) content.
	 * @return string
	 */
	public static function detect_delimiter( $content ) {
		$candidates = array( ',', ';', "\t" );

		$best       = ',';
		$best_score = 0;
		foreach ( $candidates as $delim ) {
			$score = self::score_delimiter( $content, $delim );

			// Strict '>' means an equal score never displaces the current
			// best, and $candidates is ordered with ',' first — so ties
			// naturally break toward ','.
			if ( $score > $best_score ) {
				$best_score = $score;
				$best       = $delim;
			}
		}
		return $best;
	}

	/**
	 * How well a delimiter explains the start of the file.
	 *
	 * Scored over parsed RECORDS, not physical lines. Line-based scoring was
	 * wrong in a way that only shows up on real exports: a quoted cell
	 * containing newlines spans several physical lines, and each of those
	 * continuation lines was scored as if it were its own row. A European
	 * semicolon export whose description cell held a few commas per line
	 * therefore produced a run of same-width "rows" under the COMMA reading and
	 * out-scored the real semicolon, so the whole file parsed as one column and
	 * became unmappable. Parsing records first makes the continuation lines part
	 * of the cell they belong to, which is what they are.
	 *
	 * The header's width is what a delimiter has to explain, so the score is the
	 * number of leading records that agree with it. A delimiter that yields a
	 * single column explains nothing and scores 0.
	 *
	 * @param string $content Normalized (\n) content.
	 * @param string $delim   Candidate delimiter.
	 * @return int
	 */
	private static function score_delimiter( $content, $delim ) {
		$records = self::sample_records( $content, $delim, 5 );
		if ( array() === $records ) {
			return 0;
		}

		$width = count( $records[0] );
		if ( $width < 2 ) {
			return 0;
		}

		$score = 0;
		foreach ( $records as $record ) {
			if ( count( $record ) === $width ) {
				++$score;
			}
		}

		return $score;
	}

	/**
	 * Parse the first `$limit` complete CSV records with a given delimiter.
	 *
	 * @param string $content Normalized (\n) content.
	 * @param string $delim   Delimiter.
	 * @param int    $limit   Maximum records to read.
	 * @return array<int, array<int, string|null>>
	 */
	private static function sample_records( $content, $delim, $limit ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://temp stream; PHP may spill it to its own temp file above 2 MB; the plugin writes no path.
		$handle = fopen( 'php://temp', 'r+' );
		if ( false === $handle ) {
			return array();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- php://temp stream; PHP may spill it to its own temp file above 2 MB; the plugin writes no path.
		fwrite( $handle, $content );
		rewind( $handle );

		$records = array();
		$read    = 0;
		while ( $read < $limit ) {
			$record = fgetcsv( $handle, 0, $delim, '"', '' );
			if ( false === $record || null === $record ) {
				break;
			}
			// Skip a wholly blank line: it says nothing about the delimiter.
			if ( array( null ) === $record ) {
				continue;
			}
			$records[] = $record;
			++$read;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://temp stream; PHP may spill it to its own temp file above 2 MB; the plugin writes no path.
		fclose( $handle );

		return $records;
	}
}
