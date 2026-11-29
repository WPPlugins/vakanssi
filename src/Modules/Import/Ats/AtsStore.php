<?php
/**
 * Where an ATS import keeps its uploaded CSV and its report.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Ats;

use Vakanssi\Modules\Import\Csv\CsvParser;
use Vakanssi\Security\ProtectedStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The uploaded candidates CSV is personal data, so it is kept only in
 * protected storage (the folder CVs live in: deny rules, 0700, random names,
 * 0600 files), named `ats-import-<32 hex>.csv`, with its report beside it as
 * `ats-import-<32 hex>-report.csv` and the zip of CV files, whole or still
 * arriving in chunks, as `ats-import-<32 hex>.zip` ({@see AtsZip}). The
 * fixed prefix is what lets the daily clean-up and uninstall find a file
 * whose state option is already gone; CV names are bare hex, so the two can
 * never be confused.
 *
 * Files (the CV zip and an unfinished zip upload too) leave storage on
 * "Delete the uploaded files" or "Cancel import", by
 * the daily clean-up after 7 days untouched ({@see purge_stale()}), on
 * plugin deactivation and on uninstall ({@see purge_all()}, with or without
 * the data purge opt-in), and through the personal-data eraser when one
 * holds the request's address ({@see erase()}). {@see register_upkeep()}
 * wires the clean-up and the eraser on every request, whether or not the
 * Import module runs, so a file uploaded while it ran still goes.
 *
 * There is no personal-data exporter for these files on purpose: they are
 * the site owner's own upload of another system's export, held for at most
 * the few days an import takes, and what they hold about a person becomes
 * that person's candidate record, which the plugin's exporter covers.
 */
final class AtsStore {

	/**
	 * Prefix of every file this import writes.
	 */
	const PREFIX = 'ats-import-';

	/**
	 * A stored name this import wrote. `-cv.<ext>` is the short-lived copy
	 * of one CV taken out of the zip ({@see AtsImporter}) before it is
	 * checked and stored under its own random name.
	 */
	const NAME_PATTERN = '/^ats-import-[0-9a-f]{32}(?:-report\.csv|\.csv|\.zip|-cv\.[a-z0-9]{1,10})$/';

	/**
	 * A stored zip name.
	 */
	const ZIP_PATTERN = '/^ats-import-[0-9a-f]{32}\.zip$/';

	/**
	 * Default largest upload, in bytes.
	 */
	const DEFAULT_MAX_BYTES = 52428800;

	/**
	 * Uploads untouched this long are deleted by the daily clean-up.
	 */
	const STALE_AFTER = 7 * DAY_IN_SECONDS;

	/**
	 * Daily clean-up hook. Listed in Deactivator::CRON_HOOKS, so deactivation
	 * and uninstall unschedule it.
	 */
	const CRON_HOOK = 'vakanssi/cron/ats_import_cleanup';

	/**
	 * Bytes read per pass when converting.
	 */
	const CHUNK = 1048576;

	/**
	 * Key of this import's personal-data eraser.
	 */
	const ERASER = 'vakanssi-ats-import';

	/**
	 * One well-formed UTF-8 sequence of two to four bytes, matched on raw
	 * bytes (no `u` flag, so invalid input cannot make it fail).
	 */
	const UTF8_MULTIBYTE = '/[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}/';

	/**
	 * Protected storage.
	 *
	 * @var ProtectedStorage
	 */
	private $storage;

	/**
	 * Constructor.
	 *
	 * @param ProtectedStorage|null $storage Storage.
	 */
	public function __construct( ?ProtectedStorage $storage = null ) {
		$this->storage = $storage ? $storage : new ProtectedStorage();
	}

	/**
	 * The largest CSV accepted, in bytes.
	 *
	 * @return int
	 */
	public static function max_bytes() {
		/**
		 * Filters the largest candidates CSV the ATS import accepts, in bytes.
		 *
		 * @param int $bytes Default 50 MB.
		 */
		return max( 1, (int) apply_filters( 'vakanssi/ats_import/max_bytes', self::DEFAULT_MAX_BYTES ) );
	}

	/**
	 * The smaller of the import's limit and PHP's upload limits, for messages.
	 *
	 * @return int
	 */
	public static function effective_limit() {
		$limit = self::max_bytes();
		foreach ( array( 'upload_max_filesize', 'post_max_size' ) as $directive ) {
			$server = (int) wp_convert_hr_to_bytes( (string) ini_get( $directive ) );
			if ( $server > 0 ) {
				$limit = min( $limit, $server );
			}
		}

		return $limit;
	}

	/**
	 * A new random name in this import's namespace.
	 *
	 * @param bool $report Whether it names a report.
	 * @return string
	 */
	public static function new_name( $report = false ) {
		return self::PREFIX . bin2hex( random_bytes( 16 ) ) . ( $report ? '-report' : '' ) . '.csv';
	}

	/**
	 * A new random name for a CV zip upload.
	 *
	 * @return string
	 */
	public static function new_zip_name() {
		return self::PREFIX . bin2hex( random_bytes( 16 ) ) . '.zip';
	}

	/**
	 * Whether a name is one of this import's CV zips.
	 *
	 * @param mixed $name Name.
	 * @return bool
	 */
	public static function is_zip( $name ) {
		return is_string( $name ) && 1 === preg_match( self::ZIP_PATTERN, $name );
	}

	/**
	 * Whether a name is one this import writes.
	 *
	 * @param mixed $name Name.
	 * @return bool
	 */
	public static function is_ours( $name ) {
		return is_string( $name ) && 1 === preg_match( self::NAME_PATTERN, $name );
	}

	/**
	 * The absolute path of a stored file, or false.
	 *
	 * @param mixed $name Stored name.
	 * @return string|false
	 */
	public function path( $name ) {
		return self::is_ours( $name ) ? $this->storage->resolve_path( (string) $name ) : false;
	}

	/**
	 * The path a new file of this import is written to, or false when
	 * storage cannot take it.
	 *
	 * @param string $name New name.
	 * @return string|false
	 */
	public function new_path( $name ) {
		if ( ! self::is_ours( $name ) ) {
			return false;
		}
		$this->storage->ensure();
		$dir = $this->storage->base_dir();
		if ( ! $this->storage->has_valid_location() || ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		return trailingslashit( $dir ) . $name;
	}

	/**
	 * Delete a stored file of this import. Every copy in every storage
	 * folder goes ({@see ProtectedStorage::delete_stored()}).
	 *
	 * @param mixed $name Stored name.
	 * @return void
	 */
	public function delete( $name ) {
		if ( self::is_ours( $name ) ) {
			$this->storage->delete_stored( (string) $name );
		}
	}

	/**
	 * Convert an upload once and keep it in protected storage.
	 *
	 * The bytes are read twice in 1 MB chunks and never held whole: the
	 * first pass refuses UTF-16 and NUL bytes (a binary file) and decides
	 * the encoding, the second writes the converted copy. The encoding is
	 * decided for the whole file: a file whose well-formed UTF-8 sequences
	 * of two or more bytes are at least as many as its bytes above 127 that
	 * fit no such sequence is UTF-8, and a stray invalid byte in it is
	 * cleaned in its own cell when the row is read (and the row reported);
	 * any other file is read as Windows-1252, where a pair like "É" and a
	 * no-break space happens to look like one UTF-8 sequence. A UTF-8 byte order mark is dropped, and CRLF
	 * or a lone CR becomes LF. The delimiter is sniffed once, from the start
	 * of the converted copy.
	 *
	 * @param string $tmp  Verified upload path.
	 * @param string $name The stored name to use (the caller already tracks
	 *                     it as pending), or '' for a new one.
	 * @return array<string, mixed>|string Stored-file facts, or an error code.
	 */
	public function store_upload( $tmp, $name = '' ) {
		$scan = $this->scan( $tmp );
		if ( is_string( $scan ) ) {
			return $scan;
		}

		$name = self::is_ours( $name ) ? (string) $name : self::new_name();
		$dest = $this->new_path( $name );
		if ( false === $dest ) {
			return 'storage';
		}
		if ( ! $this->convert( $tmp, $dest, 'utf8' === $scan['encoding'] ) ) {
			if ( file_exists( $dest ) ) {
				wp_delete_file( $dest );
			}
			return 'storage';
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- restricting a freshly written private file, as ProtectedStorage does for CVs.
		if ( ! chmod( $dest, 0600 ) ) {
			chmod( $dest, fileperms( dirname( $dest ) ) & 0600 );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_chmod

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the first megabyte of a file in protected storage, for the delimiter sniff.
		$sample    = (string) file_get_contents( $dest, false, null, 0, self::CHUNK );
		$delimiter = CsvParser::detect_delimiter( $sample );

		$reader = new AtsReader( $dest, $delimiter );
		$header = $reader->next();
		$offset = $reader->offset();
		$line   = $reader->line();
		$first  = null === $header ? null : $reader->next();
		$reader->close();

		if ( null === $header || null === $first ) {
			wp_delete_file( $dest );
			return null === $header ? 'parse_failed' : 'no_rows';
		}

		return array(
			'file'        => $name,
			'delimiter'   => $delimiter,
			'bytes'       => (int) filesize( $dest ),
			'headers'     => array_map(
				static function ( $cell ) {
					return AtsColumnMap::header_label( $cell );
				},
				$header['cells']
			),
			'data_offset' => $offset,
			'data_line'   => $line,
		);
	}

	/**
	 * First pass: refuse UTF-16 and binary content, and decide the encoding.
	 *
	 * @param string $tmp Upload path.
	 * @return array{encoding: string}|string `utf8` or `windows-1252`, or an error code.
	 */
	private function scan( $tmp ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streamed read of a verified upload.
		$in = fopen( $tmp, 'rb' );
		if ( false === $in ) {
			return 'upload_failed';
		}

		$sequences = 0;
		$bad       = 0;
		$carry     = '';
		$first     = true;
		$error     = '';
		while ( ! feof( $in ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- streamed read of a verified upload.
			$chunk = (string) fread( $in, self::CHUNK );
			if ( '' === $chunk ) {
				break;
			}
			if ( $first ) {
				$first = false;
				if ( self::looks_utf16( $chunk ) ) {
					$error = 'utf16';
					break;
				}
			}
			if ( false !== strpos( $chunk, "\0" ) ) {
				$error = 'not_text';
				break;
			}
			// A sequence cut by the chunk's end is counted with the next chunk.
			$buffer     = $carry . $chunk;
			$cut        = self::incomplete_tail( $buffer );
			$carry      = (string) substr( $buffer, $cut );
			$counted    = self::count_high_bytes( (string) substr( $buffer, 0, $cut ) );
			$sequences += $counted['sequences'];
			$bad       += $counted['bad'];
		}
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the stream above.

		if ( '' !== $error ) {
			return $error;
		}
		if ( $first ) {
			return 'empty';
		}
		// A sequence cut off by the end of the file is bad bytes.
		$bad += self::count_high_bytes( $carry )['bad'];

		return array( 'encoding' => $sequences >= $bad ? 'utf8' : 'windows-1252' );
	}

	/**
	 * Count the well-formed UTF-8 sequences of two or more bytes in a byte
	 * string, and the bytes above 127 that are in none of them.
	 *
	 * @param string $bytes Bytes.
	 * @return array{sequences: int, bad: int}
	 */
	private static function count_high_bytes( $bytes ) {
		$sequences = 0;
		$rest      = (string) preg_replace( self::UTF8_MULTIBYTE, '', $bytes, -1, $sequences );

		return array(
			'sequences' => (int) $sequences,
			'bad'       => strlen( $rest ) - strlen( (string) preg_replace( '/[\x80-\xFF]+/', '', $rest ) ),
		);
	}

	/**
	 * Whether the start of a file is UTF-16: a UTF-16 byte order mark, or a
	 * NUL byte in every other position of the first line's ASCII text.
	 *
	 * @param string $start First bytes of the file.
	 * @return bool
	 */
	private static function looks_utf16( $start ) {
		if ( 0 === strncmp( $start, "\xFF\xFE", 2 ) || 0 === strncmp( $start, "\xFE\xFF", 2 ) ) {
			return true;
		}
		$sample = substr( $start, 0, 512 );
		$pairs  = (int) floor( strlen( $sample ) / 2 );
		if ( $pairs < 4 ) {
			return false;
		}
		$even = 0;
		$odd  = 0;
		for ( $i = 0; $i < $pairs * 2; $i += 2 ) {
			$even += "\0" === $sample[ $i ] ? 1 : 0;
			$odd  += "\0" === $sample[ $i + 1 ] ? 1 : 0;
		}

		return ( 0 === $even && $odd >= $pairs * 0.9 ) || ( 0 === $odd && $even >= $pairs * 0.9 );
	}

	/**
	 * Second pass: write the converted copy.
	 *
	 * @param string $tmp  Upload path.
	 * @param string $dest Destination in storage (must not exist yet).
	 * @param bool   $utf8 Whether the upload is read as UTF-8 (else Windows-1252).
	 * @return bool
	 */
	private function convert( $tmp, $dest, $utf8 ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streamed copy into protected storage; WP_Filesystem has no chunked write, and 'x' refuses to overwrite.
		$in  = fopen( $tmp, 'rb' );
		$out = false === $in ? false : fopen( $dest, 'xb' );
		if ( false === $in || false === $out ) {
			if ( false !== $in ) {
				fclose( $in );
			}
			return false;
		}

		$ok      = true;
		$first   = true;
		$pending = '';
		while ( $ok && ! feof( $in ) ) {
			$chunk = (string) fread( $in, self::CHUNK );
			if ( '' === $chunk ) {
				break;
			}
			if ( $first ) {
				$first = false;
				if ( 0 === strncmp( $chunk, "\xEF\xBB\xBF", 3 ) ) {
					$chunk = (string) substr( $chunk, 3 );
				}
			}
			// Without mbstring the bytes are kept as they are, as CsvParser
			// does; every cell is scrubbed of invalid UTF-8 when it is read.
			if ( ! $utf8 && function_exists( 'mb_convert_encoding' ) ) {
				$chunk = (string) mb_convert_encoding( $chunk, 'UTF-8', 'Windows-1252' );
			}
			$chunk = $pending . $chunk;
			// A CR at the very end may be the first half of a CRLF.
			$pending = "\r" === substr( $chunk, -1 ) ? "\r" : '';
			if ( '' !== $pending ) {
				$chunk = (string) substr( $chunk, 0, -1 );
			}
			$chunk = str_replace( array( "\r\n", "\r" ), "\n", $chunk );
			$ok    = false !== fwrite( $out, $chunk );
		}
		if ( $ok && '' !== $pending ) {
			$ok = false !== fwrite( $out, "\n" );
		}
		fclose( $in );
		$ok = fclose( $out ) && $ok;
		// phpcs:enable

		return $ok;
	}

	/**
	 * Where a byte string stops being a complete UTF-8 sequence at its end:
	 * the offset of a lead byte whose sequence runs past the end, or the
	 * length when the end is complete.
	 *
	 * @param string $bytes Bytes.
	 * @return int
	 */
	private static function incomplete_tail( $bytes ) {
		$length = strlen( $bytes );
		for ( $back = 1; $back <= 3 && $back <= $length; $back++ ) {
			$byte = ord( $bytes[ $length - $back ] );
			if ( $byte < 0x80 ) {
				return $length;
			}
			if ( $byte >= 0xC0 ) {
				$need = $byte >= 0xF0 ? 4 : ( $byte >= 0xE0 ? 3 : 2 );
				return $need > $back ? $length - $back : $length;
			}
		}

		return $length;
	}

	/**
	 * Wire the clean-up and the eraser. Called by the plugin core on every
	 * request, not by the Import module: a file uploaded while the module
	 * ran must still be deleted after the module is switched off. The daily
	 * event is scheduled here too (a lookup in the cron option when it is
	 * there), so an event lost from the cron option comes back on the next
	 * page load.
	 *
	 * @return void
	 */
	public static function register_upkeep() {
		add_action( self::CRON_HOOK, array( self::class, 'purge_stale' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'add_eraser' ) );
		self::ensure_scheduled();
	}

	/**
	 * Schedule the daily clean-up once (on each load and each upload).
	 *
	 * @return void
	 */
	public static function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Daily clean-up: delete every upload and report untouched for
	 * {@see STALE_AFTER}, with its state, and any file of this import that
	 * no state names any more and that is as old.
	 *
	 * A state is deleted under its user's lock and only if, read again under
	 * it, it is still that old; while a step of that import runs it is kept
	 * until the next day.
	 *
	 * @return void
	 */
	public static function purge_stale() {
		$store = new self();
		$keep  = array();
		foreach ( AtsState::all( true ) as $option => $state ) {
			$touched = isset( $state['touched'] ) ? (int) $state['touched'] : 0;
			$user_id = AtsState::user_of( $option );
			if ( time() - $touched >= self::STALE_AFTER && AtsState::lock( $user_id ) ) {
				try {
					$state   = AtsState::get( $user_id, true );
					$touched = isset( $state['touched'] ) ? (int) $state['touched'] : 0;
					if ( time() - $touched >= self::STALE_AFTER ) {
						$store->delete_state_files( $state );
						AtsState::delete( $user_id );
						continue;
					}
				} finally {
					AtsState::unlock( $user_id );
				}
			}
			foreach ( AtsState::named_files( $state ) as $name ) {
				$keep[ $name ] = true;
			}
		}

		$store->sweep( $keep, self::STALE_AFTER );
	}

	/**
	 * Deactivation and uninstall: delete every file of this import and every
	 * state.
	 *
	 * @return void
	 */
	public static function purge_all() {
		$store = new self();
		foreach ( AtsState::all() as $option => $state ) {
			$store->delete_state_files( $state );
			delete_option( $option );
		}
		$store->sweep( array(), 0 );
	}

	/**
	 * Add this import's personal-data eraser.
	 *
	 * @param array<string, array<string, mixed>> $erasers Registered erasers.
	 * @return array<string, array<string, mixed>>
	 */
	public static function add_eraser( $erasers ) {
		$erasers                 = is_array( $erasers ) ? $erasers : array();
		$erasers[ self::ERASER ] = array(
			'eraser_friendly_name' => __( 'Vakanssi candidate imports not yet deleted', 'vakanssi' ),
			'callback'             => array( self::class, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Erase a person from pending imports: every upload or report of this
	 * import whose text holds the address (any case) is deleted, with the
	 * import state that names it, so the import cannot continue with it.
	 * One pass; the files are read in 1 MB chunks.
	 *
	 * A CV zip cannot be searched for an address cheaply (its CVs are
	 * compressed PDFs and Word files), so every pending zip, whole or still
	 * uploading, is deleted on every erasure, whoever it is for: losing an
	 * upload the admin can send again is the cost of never keeping a CV the
	 * request asked to erase. The rest of that import (its CSV, whose rows
	 * do not hold the address) stays; a state that held only the zip goes.
	 *
	 * Each user's files go under that user's lock ({@see AtsState::lock()}),
	 * so no step of that import reads rows from them, or saves a state that
	 * names them, after they are erased. While a step runs (a batch, a check,
	 * an upload), files that hold the address are kept and the response says
	 * so with `items_retained`: that step releases the lock when it ends, and
	 * the next erasure deletes them.
	 *
	 * @param string $email Address of the request.
	 * @param int    $page  Page (unused: one pass does all).
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( $email, $page = 1 ) {
		unset( $page );
		$needle   = strtolower( trim( (string) $email ) );
		$removed  = false;
		$retained = false;
		$zips     = false;
		$store    = new self();

		if ( '' !== $needle ) {
			foreach ( AtsState::all( true ) as $option => $state ) {
				$user_id = AtsState::user_of( $option );
				if ( ! AtsState::lock( $user_id ) ) {
					// A step of this import is running; its files are only read here.
					$retained = $store->state_holds( $state, $needle ) || $retained;
					$retained = self::holds_zip( $state ) || $retained;
					continue;
				}
				try {
					$state = AtsState::get( $user_id, true );
					if ( $store->state_holds( $state, $needle ) ) {
						$store->delete_state_files( $state );
						AtsState::delete( $user_id );
						$removed = true;
					} elseif ( $store->drop_zips( $user_id, $state ) ) {
						$zips = true;
					}
				} finally {
					AtsState::unlock( $user_id );
				}
			}
			$unnamed  = $store->erase_unnamed( $needle );
			$removed  = $unnamed['removed'] || $removed;
			$retained = $unnamed['retained'] || $retained;
			$zips     = $unnamed['zips'] || $zips;
		}

		$messages = array();
		if ( $removed ) {
			$messages[] = esc_html__( 'A pending import file that held this address was removed, with the unfinished import that used it.', 'vakanssi' );
		}
		if ( $zips ) {
			$messages[] = esc_html__( 'Pending zips of CV files from a candidate import were removed: their contents cannot be searched for an address.', 'vakanssi' );
		}
		if ( $retained ) {
			$messages[] = esc_html__( 'A pending candidate import is running for an administrator; erase again after it finishes.', 'vakanssi' );
		}

		return array(
			'items_removed'  => $removed || $zips,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	/**
	 * Delete a state's CV zip and unfinished zip upload, keeping the rest of
	 * the state; a state that held nothing else goes. The caller holds the
	 * user's lock.
	 *
	 * @param int                  $user_id User.
	 * @param array<string, mixed> $state   State, read under the lock.
	 * @return bool Whether there was a zip to delete.
	 */
	private function drop_zips( $user_id, array $state ) {
		if ( ! self::holds_zip( $state ) ) {
			return false;
		}
		foreach ( array( 'zip', 'zip_part' ) as $key ) {
			if ( isset( $state[ $key ]['file'] ) ) {
				$this->delete( $state[ $key ]['file'] );
			}
			unset( $state[ $key ] );
		}
		if ( ! isset( $state['phase'] ) ) {
			AtsState::delete( $user_id );
		} else {
			// The CSV import goes on, and says so when it finds no CV files
			// where it was told to expect them (never a silent import without
			// them): {@see AtsZip::erased()}.
			$state['zip'] = array(
				'file' => '',
				'gone' => AtsZip::GONE_ERASED,
			);
			AtsState::save( $user_id, $state );
		}

		return true;
	}

	/**
	 * Whether a state names a CV zip file (finished or still uploading), not
	 * just the note that one was erased.
	 *
	 * @param array<string, mixed> $state State.
	 * @return bool
	 */
	public static function holds_zip( array $state ) {
		return ! empty( $state['zip']['file'] ) || ! empty( $state['zip_part']['file'] );
	}

	/**
	 * Whether a file a state names holds the address.
	 *
	 * @param array<string, mixed> $state  State.
	 * @param string               $needle Lower-case address.
	 * @return bool
	 */
	private function state_holds( array $state, $needle ) {
		foreach ( array( 'file', 'report' ) as $key ) {
			$path = $this->path( isset( $state[ $key ] ) ? $state[ $key ] : '' );
			if ( false !== $path && self::file_contains( $path, $needle ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Delete this import's files that no state names and that hold the
	 * address.
	 *
	 * A step of an import writes its new file before a state names it (an
	 * upload, a check's report), and holds its user's lock until then. So
	 * the files are listed first, then the locks are looked at: while any is
	 * held, an unnamed file may be such a file and is kept (retained);
	 * otherwise every step that wrote a listed file has ended, and the names
	 * read after that are final for those files.
	 *
	 * An unnamed zip goes whatever the address, as every pending zip does
	 * ({@see erase()}).
	 *
	 * @param string $needle Lower-case address.
	 * @return array{removed: bool, retained: bool, zips: bool}
	 */
	private function erase_unnamed( $needle ) {
		$files = $this->own_files();
		$busy  = array() !== $files && AtsState::any_locked();
		$named = array();
		foreach ( $busy ? array() : AtsState::all( true ) as $state ) {
			foreach ( AtsState::named_files( $state ) as $name ) {
				$named[ $name ] = true;
			}
		}

		$out = array(
			'removed'  => false,
			'retained' => false,
			'zips'     => false,
		);
		foreach ( $files as $entry => $path ) {
			$zip = self::is_zip( $entry );
			// A short-lived CV copy (`-cv.<ext>`) that a dying request left
			// behind is a whole CV, and its text is usually compressed, so the
			// address cannot be looked for in it: it goes like a zip does.
			$cv = 1 === preg_match( '/-cv\.[a-z0-9]+$/', (string) $entry );
			if ( isset( $named[ $entry ] ) || ( ! $zip && ! $cv && ! self::file_contains( $path, $needle ) ) ) {
				continue;
			}
			if ( $busy ) {
				$out['retained'] = true;
				continue;
			}
			$this->delete( $entry );
			$out[ $zip ? 'zips' : 'removed' ] = true;
		}

		return $out;
	}

	/**
	 * Whether a file holds an email address, ignoring case, as a whole
	 * address: the bytes before it cannot continue its local part and the
	 * bytes after it cannot continue its domain, so `an@x.io` is not found
	 * in `jan@x.io`, `an@x.io.uk` or `an@x.iom`. Read in 1 MB chunks.
	 *
	 * @param string $path   Path.
	 * @param string $needle Lower-case address.
	 * @return bool
	 */
	private static function file_contains( $path, $needle ) {
		if ( '' === $needle ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streamed read of a file in protected storage.
		$in = fopen( $path, 'rb' );
		if ( false === $in ) {
			return false;
		}
		// Before: an ASCII byte of a local part (letters, digits, the RFC
		// 5322 specials except the quote and `|` that delimit cells) or an
		// `@`. After: an ASCII byte of a domain, or a dot that starts another
		// label. The address of a privacy request is ASCII (is_email()), so a
		// byte past 0x7F next to it (a no-break space, curly quotes, «», a
		// CJK full stop) ends it rather than continuing it. The cost: a
		// non-ASCII address that ends in the requested one (`ján@x.io` for
		// `n@x.io`) also matches, and its pending upload is deleted. Erring
		// that way loses a temporary upload; the other way keeps someone's
		// personal data.
		$pattern = '/(?<![a-z0-9.!#$%&*+\/=?^_`{}~@\-])' . preg_quote( $needle, '/' ) . '(?![a-z0-9\-_]|\.[a-z0-9])/';
		// Kept from the previous chunk: enough to see a match whose end,
		// or the two bytes after it, ran past that chunk, with the byte
		// before it.
		$keep  = strlen( $needle ) + 3;
		$tail  = '';
		$found = false;
		while ( ! $found && ! feof( $in ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- streamed read of a file in protected storage.
			$chunk = strtolower( (string) fread( $in, self::CHUNK ) );
			$end   = feof( $in ) || '' === $chunk;
			$text  = $tail . $chunk;
			if ( preg_match_all( $pattern, $text, $matches, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $matches[0] as $match ) {
					$at = (int) $match[1];
					// A match at the start of a kept tail was judged, with
					// the byte before it, in the previous chunk.
					if ( '' !== $tail && 0 === $at ) {
						continue;
					}
					// Too close to the end to see what follows: the next
					// chunk judges it.
					if ( ! $end && $at + strlen( $needle ) + 2 > strlen( $text ) ) {
						continue;
					}
					$found = true;
					break;
				}
			}
			if ( '' === $chunk ) {
				break;
			}
			$tail = substr( $text, -$keep );
		}
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the stream above.

		return $found;
	}

	/**
	 * Delete the files one state names.
	 *
	 * @param array<string, mixed> $state State.
	 * @return void
	 */
	public function delete_state_files( array $state ) {
		foreach ( AtsState::named_files( $state ) as $name ) {
			$this->delete( $name );
		}
	}

	/**
	 * Delete this import's files in the current storage folder that are
	 * not kept and are at least `$age` seconds old.
	 *
	 * @param array<string, bool> $keep Names to keep.
	 * @param int                 $age  Minimum age in seconds.
	 * @return void
	 */
	private function sweep( array $keep, $age ) {
		foreach ( $this->own_files() as $entry => $path ) {
			if ( ! isset( $keep[ $entry ] ) && time() - (int) filemtime( $path ) >= $age ) {
				$this->delete( $entry );
			}
		}
	}

	/**
	 * This import's regular files in the current storage folder, name =>
	 * path. Links are left out.
	 *
	 * @return array<string, string>
	 */
	private function own_files() {
		if ( ! $this->storage->has_valid_location() ) {
			return array();
		}
		$dir     = $this->storage->base_dir();
		$entries = is_dir( $dir ) && is_readable( $dir ) ? scandir( $dir ) : false;
		$files   = array();
		foreach ( false === $entries ? array() : $entries as $entry ) {
			$path = trailingslashit( $dir ) . $entry;
			if ( self::is_ours( $entry ) && is_file( $path ) && ! is_link( $path ) ) {
				$files[ (string) $entry ] = $path;
			}
		}

		return $files;
	}
}
