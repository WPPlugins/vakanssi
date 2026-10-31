<?php
/**
 * CSV download transport.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Streams a CSV attachment and terminates the request.
 *
 * Shared transport for the admin-post CSV downloads (the applications
 * export and the import template). Callers own
 * authorization, nonce verification, and building the escaped rows; this
 * class only owns headers + streaming. `$filename` must be a caller-generated
 * constant pattern, never user input.
 *
 * `$rows` may be any iterable, and the large exports pass a GENERATOR that
 * fetches in chunks. That is the whole point: the applications export used to
 * hand over an array of up to 50,000 fully-built rows (126.5 MB peak, having
 * materialised the result set twice), which is a fatal OOM on a 128M host and
 * leaves the user with a truncated download and no usable error. Streaming an
 * iterator keeps peak memory a function of the chunk size instead of the export
 * size.
 */
final class CsvDownload {

	/**
	 * Default rows fetched per database round trip by the chunked exports.
	 */
	const CHUNK_SIZE = 5000;

	/**
	 * The UTF-8 byte order mark every download starts with.
	 *
	 * It tells a spreadsheet that opens the file directly (Excel, on a
	 * double-click) that the bytes are UTF-8, so a Hebrew or accented name is
	 * not read in a legacy code page. CsvParser strips it again, so the import
	 * template still reads back through the importer.
	 */
	const BOM = "\xEF\xBB\xBF";

	/**
	 * Send headers and stream rows as a CSV attachment, then exit.
	 *
	 * @param string                                       $filename Attachment file name.
	 * @param iterable<int, array<int|string, string|int>> $rows Header + data rows, already escaped.
	 * @return void
	 */
	public static function stream( $filename, $rows ) {
		nocache_headers();
		PageCache::bypass();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		// Nothing downstream may buffer the whole file back into memory, which
		// would undo the chunking above. Stop as soon as a buffer refuses to
		// close (zlib.output_compression exposes an unremovable one) rather than
		// spinning on it forever.
		while ( ob_get_level() > 0 ) {
			$level = ob_get_level();
			if ( ! @ob_end_flush() || ob_get_level() >= $level ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- ob_end_flush() returns false with a notice on a buffer it cannot remove (zlib.output_compression); that false ends this loop, and the notice must not land in the CSV body.
				break;
			}
		}

		$out = fopen( 'php://output', 'w' );
		self::write( $out, $rows );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the php://output stream opened just above; not a filesystem write.

		exit;
	}

	/**
	 * Write a UTF-8 byte order mark, then the rows as CSV (LF line endings,
	 * fputcsv() quoting).
	 *
	 * The body of {@see stream()}, kept separate so a test can write the exact
	 * bytes a download sends into a memory stream and read them back.
	 *
	 * @param resource                                     $out  Open writable stream.
	 * @param iterable<int, array<int|string, string|int>> $rows Header + data rows, already escaped.
	 * @return void
	 */
	public static function write( $out, $rows ) {
		// Into the stream the caller opened (php://output for a download), like
		// every row below; nothing is written to disk.
		fprintf( $out, '%s', self::BOM );

		$since = 0;
		foreach ( $rows as $row ) {
			// $escape passed explicitly at its historic default: PHP 8.4
			// deprecates omitting it, and a deprecation notice printed by a host
			// with display_errors on would land inside the CSV body.
			fputcsv( $out, (array) $row, ',', '"', '\\' );

			// Push each chunk to the client rather than letting PHP's output
			// buffer accumulate the full response.
			++$since;
			if ( $since >= 500 ) {
				$since = 0;
				flush();
			}
		}
	}

	/**
	 * Rows fetched per database round trip by the chunked exports.
	 *
	 * @return int
	 */
	public static function chunk_size() {
		/**
		 * Filter the CSV export fetch-chunk size.
		 *
		 * Peak memory during an export is a function of this value, not of the
		 * number of rows exported. Lower it on very memory-constrained hosts.
		 *
		 * @param int $size Rows per fetch. Default 5000.
		 */
		$size = (int) apply_filters( 'vakanssi/export/chunk_size', self::CHUNK_SIZE );

		return max( 1, $size );
	}
}
