<?php
/**
 * Streamed reader over a stored ATS import file.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Ats;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads one CSV record at a time from a byte offset, so a 100,000-row file
 * is never held in memory. The file was already converted to UTF-8 with LF
 * line ends when it was stored ({@see AtsStore::store_upload()}), so the
 * line count is exact: a record starts on the line after the previous one
 * ended and spans one line plus the line breaks inside its quoted cells,
 * the rule CsvParser uses for its "Line N".
 *
 * Wholly blank records are skipped. Cells are trimmed and padded or cut to
 * the header width.
 */
final class AtsReader {

	/**
	 * Open stream.
	 *
	 * @var resource|null
	 */
	private $handle;

	/**
	 * Delimiter.
	 *
	 * @var string
	 */
	private $delimiter;

	/**
	 * Lines consumed so far.
	 *
	 * @var int
	 */
	private $line;

	/**
	 * Cells per record (0 = as read).
	 *
	 * @var int
	 */
	private $width;

	/**
	 * Open a stored file at a position.
	 *
	 * @param string $path      Absolute path.
	 * @param string $delimiter Delimiter.
	 * @param int    $offset    Byte offset to start at.
	 * @param int    $line      Lines before that offset.
	 * @param int    $width     Cells per record (0 = as read).
	 */
	public function __construct( $path, $delimiter, $offset = 0, $line = 0, $width = 0 ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streamed read of a file in protected storage; WP_Filesystem has no partial read.
		$handle          = fopen( (string) $path, 'rb' );
		$this->handle    = false === $handle ? null : $handle;
		$this->delimiter = (string) $delimiter;
		$this->line      = (int) $line;
		$this->width     = (int) $width;
		if ( null !== $this->handle && $offset > 0 ) {
			fseek( $this->handle, (int) $offset );
		}
	}

	/**
	 * Whether the file opened.
	 *
	 * @return bool
	 */
	public function ok() {
		return null !== $this->handle;
	}

	/**
	 * The next non-blank record, or null at the end.
	 *
	 * @return array{line: int, cells: string[]}|null
	 */
	public function next() {
		if ( null === $this->handle ) {
			return null;
		}

		// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- standard fgetcsv loop.
		while ( false !== ( $row = fgetcsv( $this->handle, 0, $this->delimiter, '"', '' ) ) ) {
			$start = $this->line + 1;
			$span  = 1;
			foreach ( $row as $cell ) {
				if ( is_string( $cell ) ) {
					$span += substr_count( $cell, "\n" );
				}
			}
			$this->line += $span;

			if ( array( null ) === $row ) {
				continue;
			}
			$cells = array();
			$blank = true;
			foreach ( $row as $cell ) {
				$cell    = null === $cell ? '' : trim( (string) $cell );
				$blank   = $blank && '' === $cell;
				$cells[] = $cell;
			}
			if ( $blank ) {
				continue;
			}
			if ( $this->width > 0 ) {
				$cells = array_slice( array_pad( $cells, $this->width, '' ), 0, $this->width );
			}

			return array(
				'line'  => $start,
				'cells' => $cells,
			);
		}

		return null;
	}

	/**
	 * Byte offset after the last record read.
	 *
	 * @return int
	 */
	public function offset() {
		return null === $this->handle ? 0 : (int) ftell( $this->handle );
	}

	/**
	 * Lines consumed so far.
	 *
	 * @return int
	 */
	public function line() {
		return $this->line;
	}

	/**
	 * Close the stream.
	 *
	 * @return void
	 */
	public function close() {
		if ( null !== $this->handle ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the stream opened in the constructor.
			fclose( $this->handle );
			$this->handle = null;
		}
	}
}
