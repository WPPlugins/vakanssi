<?php
/**
 * The CV zip of an ATS import: limits, chunk writes and the integrity check.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Ats;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The browser sends the zip of CV files in chunks
 * ({@see AtsImportPage::handle_zip_chunk()}); this class holds what those
 * requests share and never opens an entry of the zip. The file lives in
 * protected storage under an {@see AtsStore::new_zip_name()} name, 0600, and
 * is named in the user's state ({@see AtsState}): under `zip_part` while
 * chunks arrive, under `zip` once it is whole and checked.
 *
 * A finished upload is checked once ({@see verify()}): it opens as a zip
 * with ZipArchive's consistency check, its end-of-central-directory record
 * is there, and it has at most {@see max_entries()} entries. Reading the
 * entries, matching and attaching CVs come later and are not here.
 */
final class AtsZip {

	/**
	 * Default largest zip, in bytes (4 GB).
	 */
	const DEFAULT_MAX_BYTES = 4294967296;

	/**
	 * Default most entries a zip may hold.
	 */
	const DEFAULT_MAX_ENTRIES = 200000;

	/**
	 * Default chunk the browser sends, in bytes (5 MB).
	 */
	const DEFAULT_CHUNK_BYTES = 5242880;

	/**
	 * Room left under `post_max_size` for the rest of a chunk request (the
	 * multipart boundaries and the other fields).
	 */
	const POST_OVERHEAD = 65536;

	/**
	 * Free disk space needed, as a multiple of the zip's size: the zip, and
	 * room for the CVs taken out of it.
	 */
	const DISK_FACTOR = 2;

	/**
	 * Bytes copied per pass when a chunk is appended.
	 */
	const COPY_BYTES = 1048576;

	/**
	 * The end-of-central-directory record: its signature, its fixed size,
	 * and the longest comment that may follow it.
	 */
	const EOCD_SIGNATURE = "PK\x05\x06";
	const EOCD_SIZE      = 22;
	const EOCD_COMMENT   = 65535;

	/**
	 * The zip64 end record and its locator (which sits right before the
	 * plain end record), and the values a plain record saturates when the
	 * real ones are in the zip64 record.
	 */
	const ZIP64_SIGNATURE   = "PK\x06\x06";
	const ZIP64_RECORD_SIZE = 56;
	const LOCATOR_SIGNATURE = "PK\x06\x07";
	const LOCATOR_SIZE      = 20;
	const ENTRIES_SATURATED = 0xFFFF;
	const FIELD_SATURATED   = 0xFFFFFFFF;

	/**
	 * The smallest central-directory header (no name, extra or comment).
	 */
	const CENTRAL_HEADER_SIZE = 46;

	/**
	 * The bytes {@see layout()} reads from the end of a zip: the end record
	 * with the longest comment, and the zip64 locator before it. libzip
	 * searches the same window for the end record.
	 */
	const SCAN_WINDOW = self::EOCD_SIZE + self::EOCD_COMMENT + self::LOCATOR_SIZE;

	/**
	 * How far before the last 64 KB {@see layout()} looks for an end record
	 * when the window has none, to tell a zip followed by other data (16 MB)
	 * from a cut or garbled file.
	 */
	const SCAN_BACK = 16777216;

	/**
	 * Default largest central directory, in bytes (64 MB).
	 */
	const DEFAULT_MAX_DIRECTORY_BYTES = 67108864;

	/**
	 * Internal switch for the whole CV zip feature: on now that the import
	 * reads the zip and attaches the CVs. There is no filter and no setter,
	 * so nothing in a request can change it; a test flips it with
	 * reflection.
	 *
	 * @var bool
	 */
	private static $enabled = true;

	/**
	 * Whether the CV zip is offered and its handlers answer.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return self::$enabled;
	}

	/**
	 * Whether this server can check a zip at all.
	 *
	 * @return bool
	 */
	public static function supported() {
		return class_exists( '\ZipArchive' );
	}

	/**
	 * The largest zip accepted, in bytes.
	 *
	 * @return int
	 */
	public static function max_bytes() {
		/**
		 * Filters the largest CV zip the ATS import accepts, in bytes.
		 *
		 * @param int $bytes Default 4 GB.
		 */
		$bytes = (int) apply_filters( 'vakanssi/ats_import/max_zip_bytes', min( self::DEFAULT_MAX_BYTES, PHP_INT_MAX ) );

		return max( 1, $bytes );
	}

	/**
	 * The most entries a zip may hold.
	 *
	 * @return int
	 */
	public static function max_entries() {
		/**
		 * Filters the most entries (files and folders) a CV zip may hold.
		 *
		 * @param int $entries Default 200,000.
		 */
		return max( 1, (int) apply_filters( 'vakanssi/ats_import/max_zip_entries', self::DEFAULT_MAX_ENTRIES ) );
	}

	/**
	 * The chunk size the browser sends: the filtered size, but no larger
	 * than PHP takes in one upload (`upload_max_filesize`) or one request
	 * (`post_max_size`, less room for the rest of the request).
	 *
	 * @return int Bytes, at least 1.
	 */
	public static function chunk_bytes() {
		/**
		 * Filters the size of one chunk of the CV zip upload, in bytes. The
		 * server's own upload limits still apply when they are smaller.
		 *
		 * @param int $bytes Default 5 MB.
		 */
		$bytes  = (int) apply_filters( 'vakanssi/ats_import/zip_chunk_bytes', self::DEFAULT_CHUNK_BYTES );
		$upload = (int) wp_convert_hr_to_bytes( (string) ini_get( 'upload_max_filesize' ) );
		$post   = (int) wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
		if ( $upload > 0 ) {
			$bytes = min( $bytes, $upload );
		}
		if ( $post > 0 ) {
			$bytes = min( $bytes, max( 1, $post - self::POST_OVERHEAD ) );
		}

		return max( 1, $bytes );
	}

	/**
	 * Free space on the disk that holds a folder, in bytes, or null when it
	 * cannot be measured (the function is disabled, or it fails).
	 *
	 * @param string $dir Folder.
	 * @return float|null
	 */
	public static function disk_free( $dir ) {
		$free = null;
		if ( function_exists( 'disk_free_space' ) && is_dir( $dir ) ) {
			$measured = disk_free_space( $dir );
			$free     = false === $measured ? null : (float) $measured;
		}

		/**
		 * Filters the free disk space measured for the CV zip upload. A test
		 * seam: it lets a test simulate a full or unmeasurable disk.
		 *
		 * @param float|null $free Bytes free, or null when unknown.
		 * @param string     $dir  The storage folder measured.
		 */
		$free = apply_filters( 'vakanssi/ats_import/disk_free_bytes', $free, (string) $dir );

		return is_int( $free ) || is_float( $free ) ? (float) $free : null;
	}

	/**
	 * Whether the disk has room for the rest of an upload: twice the zip's
	 * size, less what is already written. Unknown free space allows it.
	 *
	 * @param string $dir      Storage folder.
	 * @param int    $total    Declared size of the zip.
	 * @param int    $received Bytes already written.
	 * @return bool
	 */
	public static function has_room( $dir, $total, $received ) {
		$free = self::disk_free( $dir );

		return null === $free || $free >= (float) self::DISK_FACTOR * (float) $total - (float) $received;
	}

	/**
	 * What names one browser's file across requests: a hash of what the
	 * browser says about it (name, size, last change), so the name itself
	 * is not stored.
	 *
	 * @param string $client What the browser sent.
	 * @return string
	 */
	public static function fingerprint( $client ) {
		return hash( 'sha256', 'vakanssi_ats_zip|' . (string) $client );
	}

	/**
	 * The note a state keeps (as `zip` => `file` '', `gone` => this) when a
	 * privacy erasure deleted the CV zip its CSV import was to use.
	 */
	const GONE_ERASED = 'erased';

	/**
	 * Whether a privacy erasure deleted this state's CV zip.
	 *
	 * @param array<string, mixed> $state State.
	 * @return bool
	 */
	public static function erased( array $state ) {
		return isset( $state['zip']['gone'] ) && self::GONE_ERASED === $state['zip']['gone'];
	}

	/**
	 * What names the zip an import would read: its stored name and size, or
	 * '' when the state has none, or `gone` when the file is no longer in
	 * storage (cancelled, erased, cleaned up). A stored check keeps it, so a
	 * zip replaced or deleted after the check makes the check stale.
	 *
	 * @param array<string, mixed> $state State.
	 * @return string
	 */
	public static function identity( array $state ) {
		if ( self::erased( $state ) ) {
			return 'gone';
		}
		if ( empty( $state['zip']['file'] ) ) {
			return '';
		}
		$path = ( new AtsStore() )->path( (string) $state['zip']['file'] );
		if ( false === $path || ! is_file( $path ) ) {
			return 'gone';
		}

		return (string) $state['zip']['file'] . '|' . (int) filesize( $path );
	}

	/**
	 * What the upload form posts to name a finished zip, without putting the
	 * stored file name in the page.
	 *
	 * @param array<string, mixed> $state State.
	 * @return string '' when the state has no finished zip.
	 */
	public static function token( array $state ) {
		if ( empty( $state['zip']['file'] ) ) {
			return '';
		}

		return sanitize_key( wp_hash( 'vakanssi_ats_zip|' . (string) $state['zip']['file'] ) );
	}

	/**
	 * Create an empty file for a new upload, 0600.
	 *
	 * @param string $path New path (must not exist).
	 * @return bool
	 */
	public static function create( $path ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- a new private file in protected storage; 'x' refuses to overwrite, and chmod() narrows it as ProtectedStorage does for CVs.
		$out = fopen( $path, 'xb' );
		if ( false === $out ) {
			return false;
		}
		fclose( $out );
		if ( ! chmod( $path, 0600 ) ) {
			chmod( $path, fileperms( dirname( $path ) ) & 0600 );
		}
		// phpcs:enable

		return true;
	}

	/**
	 * Append one chunk to a stored upload. The caller holds the user's lock
	 * and has checked that the file is `$offset` bytes long. A chunk that is
	 * not written whole is cut off again, so the file stays a prefix of the
	 * upload.
	 *
	 * @param string $path   Stored upload.
	 * @param string $tmp    The chunk PHP received.
	 * @param int    $offset Current size of the stored upload.
	 * @param int    $length Bytes in the chunk.
	 * @return bool Whether the file is now `$offset + $length` bytes long.
	 */
	public static function append( $path, $tmp, $offset, $length ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streamed append to a private upload in protected storage; WP_Filesystem has no chunked write.
		$in  = fopen( $tmp, 'rb' );
		$out = false === $in ? false : fopen( $path, 'r+b' );
		if ( false === $in || false === $out ) {
			if ( false !== $in ) {
				fclose( $in );
			}
			return false;
		}

		$ok      = 0 === fseek( $out, (int) $offset );
		$written = 0;
		while ( $ok && ! feof( $in ) ) {
			$bytes = (string) fread( $in, self::COPY_BYTES );
			if ( '' === $bytes ) {
				break;
			}
			$put      = fwrite( $out, $bytes );
			$ok       = strlen( $bytes ) === $put;
			$written += (int) $put;
		}
		$ok = $ok && (int) $length === $written && fflush( $out );
		if ( ! $ok ) {
			ftruncate( $out, (int) $offset );
		}
		fclose( $in );
		$ok = fclose( $out ) && $ok;
		// phpcs:enable
		clearstatcache( true, $path );

		return $ok && (int) filesize( $path ) === (int) $offset + (int) $length;
	}

	/**
	 * Check a finished upload: {@see open()} it (which applies
	 * {@see layout()} first), then compare the entries libzip counts with
	 * {@see max_entries()} once more, and refuse a zip with no file in it
	 * (`zip_empty`; folder entries are not files). No entry is read.
	 *
	 * @param string $path Stored upload.
	 * @return array{entries: int}|string The entry count, or an error code.
	 */
	public static function verify( $path ) {
		$zip = self::open( $path );
		if ( is_string( $zip ) ) {
			return $zip;
		}
		$entries = (int) $zip->numFiles; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive's own property.
		// Only file entries count as content: a folder entry ends in a slash,
		// or in a backslash (a zip written on Windows; see AtsCvIndex).
		// Names only; no entry is read. The loop stops at the first file.
		$files = 0;
		$scan  = min( $entries, self::max_entries() );
		for ( $i = 0; $i < $scan; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( is_string( $name ) && '/' !== substr( AtsCvIndex::normalise_name( $name ), -1 ) ) {
				$files = 1;
				break;
			}
		}
		$zip->close();
		// A backstop: layout() has already compared the count libzip reads.
		if ( $entries > self::max_entries() ) {
			return 'zip_too_many_entries';
		}

		if ( $files < 1 ) {
			return 'zip_empty';
		}

		return array( 'entries' => $entries );
	}

	/**
	 * The only way this import opens an uploaded zip. It applies
	 * {@see layout()} first and calls ZipArchive::open only on a zip that
	 * passes, always with ZipArchive::CHECKCONS: layout()'s model (libzip
	 * takes only a record that reaches the end of the file) holds under that
	 * check, so it must never be dropped, because libzip reads the whole
	 * central directory into native memory, outside PHP's memory_limit, and
	 * a zip it reads differently from this plugin can make that cost
	 * anything (review r1: 3,000,000 entries, +736 MB; review r2: a fake end
	 * record in the comment, a stale zip64 record, a 196 MB directory of
	 * 1,000 entries). The step that reads CVs out of the zip must open it
	 * here too, never with `new \ZipArchive()` directly.
	 *
	 * @param string $path Stored upload.
	 * @return \ZipArchive|string The open zip (the caller closes it), or an error code.
	 */
	public static function open( $path ) {
		if ( ! self::supported() ) {
			return 'zip_unsupported';
		}
		$layout = self::layout( $path );
		if ( is_string( $layout ) ) {
			return $layout;
		}
		/**
		 * Fires right before ZipArchive opens an uploaded zip that passed
		 * AtsZip::layout(). A test seam: a test counts it to prove that a
		 * refused zip never reached libzip.
		 *
		 * @param string $path The zip.
		 */
		do_action( 'vakanssi/ats_import/zip_opening', (string) $path );
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $path, \ZipArchive::CHECKCONS ) ) {
			return 'zip_invalid';
		}

		return $zip;
	}

	/**
	 * The largest central directory accepted, in bytes. It bounds what
	 * libzip reads into memory when it opens the zip, which the entry count
	 * does not: names, extra fields and comments can each be 64 KB.
	 *
	 * @return int
	 */
	public static function max_directory_bytes() {
		/**
		 * Filters the largest central directory (the zip's list of files) the
		 * ATS import opens, in bytes.
		 *
		 * @param int $bytes Default 64 MB.
		 */
		return max( 1, (int) apply_filters( 'vakanssi/ats_import/max_zip_directory_bytes', self::DEFAULT_MAX_DIRECTORY_BYTES ) );
	}

	/**
	 * Read a zip's layout from its last bytes and accept it only when libzip
	 * cannot read it any other way:
	 *
	 * 1. In the window libzip searches (the last 65,535 + 22 bytes, plus the
	 *    zip64 locator's 20), a signature counts as an end record of this
	 *    file only when it agrees with its own position: a zip64 locator sits
	 *    right before it, or its central directory ends exactly where it
	 *    starts. A signature that does not is data inside an entry (a .docx
	 *    is a zip, and Info-ZIP stores it as it is; its offsets count from
	 *    its own start) and is ignored. No real record in the window is
	 *    `zip_invalid`, unless one sits further back (up to
	 *    {@see SCAN_BACK}): then the zip is followed by other data, which is
	 *    `zip_layout`. Among the signatures whose comment length makes them
	 *    end exactly at the end of the file there must be exactly one (with
	 *    its consistency check, which {@see open()} always asks for, libzip
	 *    accepts no other record: measured, it refuses a zip with even one
	 *    byte after its record's comment). Two (a fake record in the real
	 *    one's comment) are refused: which one libzip takes is not ours to
	 *    guess.
	 * 2. A zip64 locator right before the end record is always followed,
	 *    whatever the plain record says, as libzip follows it. The zip64
	 *    record must be where it points, and its values govern; a plain
	 *    value that is not saturated must equal it.
	 * 3. One disk only; the entries it counts are at most
	 *    {@see max_entries()}, its central directory at most
	 *    {@see max_directory_bytes()}, and the directory ends exactly where
	 *    the (zip64) end record starts, large enough for its entries.
	 *
	 * Refused zips get `zip_too_many_entries`, `zip_directory_too_large`,
	 * `zip_layout` (an end record is there but the layout is one this import
	 * does not read: data after the zip, a second record; the file may open
	 * on a computer) or `zip_invalid` (no end record at all: cut short, or
	 * not a zip). Real exports pass: one record, no comment (measured on
	 * Workable's sample and zips written by Python, Info-ZIP and macOS).
	 *
	 * @param string $path File.
	 * @return array{entries: int, cd_size: int, cd_offset: int, zip64: bool}|string The layout, or an error code.
	 */
	public static function layout( $path ) {
		$size = (int) filesize( $path );
		if ( $size < self::EOCD_SIZE ) {
			return 'zip_invalid';
		}
		$read = min( $size, self::SCAN_WINDOW );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the last 64 KB of a private upload in protected storage.
		$tail = (string) file_get_contents( $path, false, null, $size - $read, $read );
		$base = $size - $read;

		// 1. Exactly one candidate record: one that is a real record of this
		// file (its directory ends where the record starts) and reaches the
		// end of the file. Other signatures are data inside entries (a stored
		// .docx carries its own end record, whose offsets are its own).
		$records    = self::records( $tail, $base );
		$real       = false;
		$candidates = array();
		foreach ( $records as $offset => $record ) {
			$real = $real || $record['agrees'];
			if ( $record['reaches'] ) {
				$candidates[] = $offset;
			}
		}
		if ( ! $real ) {
			// No end record of this file in the window: cut short or not a
			// zip, unless one sits before more than the window of trailing
			// data (a zip with junk after it).
			return self::record_before( $path, $base ) ? 'zip_layout' : 'zip_invalid';
		}
		if ( 1 !== count( $candidates ) ) {
			// Real records that do not end the file (data after the zip), or
			// two signatures that do (a fake one in the real one's comment:
			// which one libzip takes is not ours to guess).
			return 'zip_layout';
		}
		$at    = $candidates[0];
		$plain = unpack( 'vdisk/vcd_disk/vdisk_entries/ventries/Vcd_size/Vcd_offset/vcomment', substr( $tail, $at + 4, 18 ) );
		if ( ! is_array( $plain ) ) {
			return 'zip_layout';
		}
		$locator    = $at - self::LOCATOR_SIZE;
		$has_zip64  = $locator >= 0 && self::LOCATOR_SIGNATURE === substr( $tail, $locator, 4 );
		$single     = array( 0 );
		$disk_entry = (int) $plain['disk_entries'] === (int) $plain['entries'];
		if ( $has_zip64 ) {
			// A zip64 writer may saturate the plain disk fields too; the zip64
			// record's own disk fields are checked instead.
			$single[]   = self::ENTRIES_SATURATED;
			$disk_entry = $disk_entry || self::ENTRIES_SATURATED === (int) $plain['disk_entries'];
		}
		if ( ! in_array( (int) $plain['disk'], $single, true ) || ! in_array( (int) $plain['cd_disk'], $single, true ) || ! $disk_entry ) {
			return 'zip_layout';
		}
		$layout = array(
			'entries'   => (int) $plain['entries'],
			'cd_size'   => (int) $plain['cd_size'],
			'cd_offset' => (int) $plain['cd_offset'],
			'zip64'     => false,
		);
		$limit  = $base + $at;

		// 2. A zip64 locator right before it is always followed.
		if ( $has_zip64 ) {
			$z64 = self::zip64_layout( $path, $tail, $base, $locator );
			if ( is_string( $z64 ) ) {
				return $z64;
			}
			$saturated = array(
				'entries'   => self::ENTRIES_SATURATED,
				'cd_size'   => self::FIELD_SATURATED,
				'cd_offset' => self::FIELD_SATURATED,
			);
			foreach ( $saturated as $key => $mark ) {
				if ( $mark !== $layout[ $key ] && $layout[ $key ] !== $z64['layout'][ $key ] ) {
					return 'zip_layout';
				}
			}
			$layout = $z64['layout'];
			$limit  = $z64['at'];
		}

		// 3. The caps, then a directory that fits exactly.
		if ( $layout['entries'] < 0 || $layout['cd_size'] < 0 || $layout['cd_offset'] < 0 ) {
			return 'zip_layout';
		}
		if ( $layout['entries'] > self::max_entries() ) {
			return 'zip_too_many_entries';
		}
		if ( $layout['cd_size'] > self::max_directory_bytes() ) {
			return 'zip_directory_too_large';
		}
		if ( $layout['cd_offset'] + $layout['cd_size'] !== $limit || $layout['entries'] * self::CENTRAL_HEADER_SIZE > $layout['cd_size'] ) {
			return 'zip_layout';
		}

		return $layout;
	}

	/**
	 * The end-record signatures in a tail that have room for a whole record,
	 * each with whether its comment length reaches the tail's end (the end
	 * of the file) exactly, and whether it agrees with its own position: a
	 * zip64 locator sits right before it, or its central directory
	 * (`cd_offset + cd_size`) ends exactly where it starts. A signature
	 * inside a stored .docx or .zip entry fails the second test, because its
	 * offsets count from that file's own start.
	 *
	 * @param string $tail The file's last bytes.
	 * @param int    $base Where the tail starts in the file.
	 * @return array<int, array{reaches: bool, agrees: bool}> Offsets in the tail.
	 */
	private static function records( $tail, $base ) {
		$found  = array();
		$length = strlen( $tail );
		for ( $at = strpos( $tail, self::EOCD_SIGNATURE ); false !== $at; $at = strpos( $tail, self::EOCD_SIGNATURE, $at + 1 ) ) {
			if ( $length - $at < self::EOCD_SIZE ) {
				break;
			}
			$fields = unpack( 'vdisk/vcd_disk/vdisk_entries/ventries/Vcd_size/Vcd_offset/vcomment', substr( $tail, $at + 4, 18 ) );
			if ( ! is_array( $fields ) ) {
				continue;
			}
			$locator      = $at - self::LOCATOR_SIZE >= 0 && self::LOCATOR_SIGNATURE === substr( $tail, $at - self::LOCATOR_SIZE, 4 );
			$found[ $at ] = array(
				'reaches' => $length === $at + self::EOCD_SIZE + (int) $fields['comment'],
				'agrees'  => $locator || (int) $fields['cd_offset'] + (int) $fields['cd_size'] === $base + $at,
			);
		}

		return $found;
	}

	/**
	 * Whether a real end record sits before the window {@see layout()}
	 * reads, looking back at most {@see SCAN_BACK} bytes: the zip is followed
	 * by more than 64 KB of other data. A truncated zip has none.
	 *
	 * @param string $path File.
	 * @param int    $base Where the window starts in the file.
	 * @return bool
	 */
	private static function record_before( $path, $base ) {
		$block = 1048576;
		$stop  = max( 0, $base - self::SCAN_BACK );
		for ( $end = $base; $end > $stop; $end -= $block ) {
			$start = max( $stop, $end - $block );
			$want  = $end - $start + self::EOCD_SIZE - 1;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a block of a private upload in protected storage.
			$bytes = (string) file_get_contents( $path, false, null, $start, $want );
			for ( $at = strpos( $bytes, self::EOCD_SIGNATURE ); false !== $at; $at = strpos( $bytes, self::EOCD_SIGNATURE, $at + 1 ) ) {
				$fields = strlen( $bytes ) - $at >= self::EOCD_SIZE ? unpack( 'Vcd_size/Vcd_offset', substr( $bytes, $at + 12, 8 ) ) : false;
				if ( is_array( $fields ) && (int) $fields['cd_offset'] + (int) $fields['cd_size'] === $start + $at ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The zip64 end record a locator points to. One disk only; the record
	 * must start exactly where the locator says, end before the locator,
	 * and carry its signature.
	 *
	 * @param string $path    File.
	 * @param string $tail    The file's last bytes.
	 * @param int    $base    Where the tail starts in the file.
	 * @param int    $locator Where the locator starts in the tail.
	 * @return array{layout: array{entries: int, cd_size: int, cd_offset: int, zip64: bool}, at: int}|string
	 */
	private static function zip64_layout( $path, $tail, $base, $locator ) {
		$pointer = unpack( 'Vdisk/Poffset/Vdisks', substr( $tail, $locator + 4, 16 ) );
		if ( ! is_array( $pointer ) || 0 !== (int) $pointer['disk'] || 1 !== (int) $pointer['disks'] ) {
			return 'zip_layout';
		}
		$at = (int) $pointer['offset'];
		if ( $at < 0 || $at + self::ZIP64_RECORD_SIZE > $base + $locator ) {
			return 'zip_layout';
		}
		if ( $at >= $base ) {
			$bytes = (string) substr( $tail, $at - $base, self::ZIP64_RECORD_SIZE );
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 56 bytes of a private upload in protected storage.
			$bytes = (string) file_get_contents( $path, false, null, $at, self::ZIP64_RECORD_SIZE );
		}
		if ( self::ZIP64_RECORD_SIZE !== strlen( $bytes ) || self::ZIP64_SIGNATURE !== substr( $bytes, 0, 4 ) ) {
			return 'zip_layout';
		}
		$fields = unpack( 'Vdisk/Vcd_disk/Pdisk_entries/Pentries/Pcd_size/Pcd_offset', substr( $bytes, 16, 40 ) );
		if ( ! is_array( $fields ) || 0 !== (int) $fields['disk'] || 0 !== (int) $fields['cd_disk'] || (int) $fields['disk_entries'] !== (int) $fields['entries'] ) {
			return 'zip_layout';
		}

		return array(
			'layout' => array(
				'entries'   => (int) $fields['entries'],
				'cd_size'   => (int) $fields['cd_size'],
				'cd_offset' => (int) $fields['cd_offset'],
				'zip64'     => true,
			),
			'at'     => $at,
		);
	}
}
