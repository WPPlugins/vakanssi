<?php
/**
 * The entries of a stored CV zip, as a lookup.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Ats;

use Vakanssi\Modules\Import\Sources\AbstractSource;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the names of the entries in a stored CV zip ({@see AtsZip}) and
 * answers which entry holds a row's CV. Nothing is extracted: an entry name
 * is a lookup key and never a path, and the zip is opened only through
 * {@see AtsZip::open()}, which applies the layout rule before libzip.
 *
 * Which entries count: files only. Folders, symlinks (a Unix mode of
 * 0xA000 in the external attributes), Mac resource-fork copies (`__MACOSX/`
 * and `._name`), `.DS_Store`, and any name that tries to leave its folder
 * (a `..` part, a leading slash or a drive letter) are ignored and counted.
 * Backslashes are folder separators, so `resumes\` is a folder.
 */
final class AtsCvIndex {

	/**
	 * Folder name of Workable's export that holds the CVs:
	 * `resumes/<job_id>/<id>/download/<download>`.
	 */
	const WORKABLE_ROOT   = 'resumes';
	const WORKABLE_LEAF   = 'download';
	const WORKABLE_DEPTH  = 5;
	const SYMLINK_MODE    = 0xA000;
	const FILE_TYPE_MASK  = 0xF000;
	const PRESET_GENERIC  = 'generic';
	const PRESET_WORKABLE = 'workable';

	/**
	 * Most times an entry may grow when it is read: the bytes it gives
	 * against the compressed bytes the zip says it holds (decision #12).
	 */
	const MAX_RATIO = 100;

	/**
	 * Bytes read from an entry per pass.
	 */
	const READ_BYTES = 65536;

	/**
	 * What {@see match()} says about a row: it names no CV, the zip has it
	 * once, the zip has no entry for it, two entries claim it, or its entry
	 * may not be imported (see `why`: `type` or `size`).
	 */
	const NONE      = 'none';
	const MATCHED   = 'matched';
	const MISSING   = 'missing';
	const AMBIGUOUS = 'ambiguous';
	const REFUSED   = 'refused';

	/**
	 * The open zip (owned by this index; {@see close()} closes it).
	 *
	 * @var \ZipArchive|null
	 */
	private $zip;

	/**
	 * Preset the rows are matched by.
	 *
	 * @var string
	 */
	private $preset;

	/**
	 * Files in the zip that may hold a CV.
	 *
	 * @var int
	 */
	private $candidates = 0;

	/**
	 * Files in the zip that never can (counted, not read).
	 *
	 * @var int
	 */
	private $ignored = 0;

	/**
	 * Lookup key => entry index, for files that may hold a CV.
	 *
	 * @var array<string, int>
	 */
	private $keys = array();

	/**
	 * Lookup keys that two or more entries have.
	 *
	 * @var array<string, true>
	 */
	private $shared = array();

	/**
	 * Entries the check found several rows naming, by entry index.
	 *
	 * @var array<int, true>
	 */
	private $contested = array();

	/**
	 * @param \ZipArchive $zip    Open zip.
	 * @param string      $preset Preset key.
	 */
	private function __construct( \ZipArchive $zip, $preset ) {
		$this->zip    = $zip;
		$this->preset = (string) $preset;
	}

	/**
	 * Open a stored zip and index its entry names.
	 *
	 * @param string $path   Stored zip.
	 * @param string $preset Preset key ({@see AtsColumnMap::PRESET_WORKABLE} or generic).
	 * @return AtsCvIndex|string The index (the caller closes it), or an {@see AtsZip::open()} error code.
	 */
	public static function open( $path, $preset ) {
		$zip = AtsZip::open( $path );
		if ( is_string( $zip ) ) {
			return $zip;
		}
		$index = new self( $zip, $preset );
		$index->scan();

		return $index;
	}

	/**
	 * Close the zip.
	 *
	 * @return void
	 */
	public function close() {
		if ( null !== $this->zip ) {
			$this->zip->close();
			$this->zip = null;
		}
	}

	/**
	 * Files that may hold a CV.
	 *
	 * @return int
	 */
	public function candidates() {
		return $this->candidates;
	}

	/**
	 * Files that never hold a CV (avatars, attachments, resource forks,
	 * symlinks, names that leave their folder).
	 *
	 * @return int
	 */
	public function ignored() {
		return $this->ignored;
	}

	/**
	 * An entry name with backslashes as folder separators.
	 *
	 * @param string $name Raw entry name.
	 * @return string
	 */
	public static function normalise_name( $name ) {
		return str_replace( '\\', '/', (string) $name );
	}

	/**
	 * Walk the entry names once.
	 *
	 * @return void
	 */
	private function scan() {
		$count = min( (int) $this->zip->numFiles, AtsZip::max_entries() ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive's own property.
		for ( $i = 0; $i < $count; $i++ ) {
			$name = $this->zip->getNameIndex( $i );
			if ( ! is_string( $name ) ) {
				continue;
			}
			$name = self::normalise_name( $name );
			if ( '' === $name || '/' === substr( $name, -1 ) ) {
				continue; // A folder.
			}
			$parts = explode( '/', $name );
			if ( ! $this->usable( $name, $parts ) || $this->is_symlink( $i ) ) {
				++$this->ignored;
				continue;
			}
			$this->consider( $i, $parts );
		}
	}

	/**
	 * Whether a file name may be a CV at all: it stays inside its folder and
	 * is not what a Mac or Windows adds beside the real files.
	 *
	 * @param string   $name  Normalised name.
	 * @param string[] $parts Its parts.
	 * @return bool
	 */
	private function usable( $name, array $parts ) {
		if ( false !== strpos( $name, "\0" ) || '' === $parts[0] || 1 === preg_match( '/^[A-Za-z]:/', $parts[0] ) ) {
			return false;
		}
		$base = (string) end( $parts );
		if ( '.DS_Store' === $base || 'Thumbs.db' === $base || 0 === strpos( $base, '._' ) ) {
			return false;
		}
		foreach ( $parts as $part ) {
			if ( '..' === $part || '.' === $part || '__MACOSX' === $part ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether an entry is a symbolic link (a Unix mode of 0xA000 in its
	 * external attributes).
	 *
	 * @param int $i Entry index.
	 * @return bool
	 */
	private function is_symlink( $i ) {
		$opsys = 0;
		$attr  = 0;
		if ( ! $this->zip->getExternalAttributesIndex( $i, $opsys, $attr ) || \ZipArchive::OPSYS_UNIX !== $opsys ) {
			return false;
		}

		return self::SYMLINK_MODE === ( ( (int) $attr >> 16 ) & self::FILE_TYPE_MASK );
	}

	/**
	 * Take one usable file into the index, or count it as ignored when this
	 * preset never finds a CV there.
	 *
	 * @param int      $i     Entry index.
	 * @param string[] $parts Normalised name parts.
	 * @return void
	 */
	private function consider( $i, array $parts ) {
		if ( self::PRESET_WORKABLE === $this->preset ) {
			$tail = self::workable_tail( $parts );
			if ( null === $tail ) {
				++$this->ignored;
				return;
			}
			$key = self::workable_key( $tail[0], $tail[1], $tail[2] );
		} else {
			$key = self::generic_key( (string) end( $parts ) );
		}
		++$this->candidates;
		if ( isset( $this->keys[ $key ] ) ) {
			$this->shared[ $key ] = true;
		} else {
			$this->keys[ $key ] = $i;
		}
	}

	/**
	 * A name as the CSV spells it: composed Unicode (macOS writes file names
	 * decomposed), and in the case of a generic match, lower case.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private static function fold_name( $name ) {
		// A control character (a tab, a newline) cannot be told apart in a CSV
		// cell and a zip name alike, so neither side keeps one.
		$name = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $name );
		if ( class_exists( '\Normalizer' ) ) {
			$composed = \Normalizer::normalize( $name, \Normalizer::FORM_C );
			$name     = false === $composed ? $name : $composed;
		}

		return $name;
	}

	/**
	 * Lookup key of a Workable CV: `<job_id>/<id>/<download>`.
	 *
	 * @param string $job_id   Job id.
	 * @param string $id       Application id.
	 * @param string $download File name.
	 * @return string
	 */
	private static function workable_key( $job_id, $id, $download ) {
		return self::fold_name( $job_id . '/' . $id . '/' . $download );
	}

	/**
	 * Lookup key of a CV found by file name: the name in lower case.
	 *
	 * @param string $basename File name without folders.
	 * @return string
	 */
	private static function generic_key( $basename ) {
		$name = self::fold_name( $basename );

		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
	}

	/**
	 * Mark entries that several rows name (the check stores them as
	 * `cv_shared`): {@see match()} then answers ambiguous for each of them, so
	 * a step that matches one row at a time agrees with the check, which saw
	 * every row.
	 *
	 * @param int[] $entries Entry indexes.
	 * @return void
	 */
	public function contest( array $entries ) {
		foreach ( $entries as $entry ) {
			$this->contested[ (int) $entry ] = true;
		}
	}

	/**
	 * Which entry holds a row's CV.
	 *
	 * Workable rows are found by `<job_id>/<id>/<download>`; other rows by
	 * the file name in their CV column, without regard to case or folders.
	 * A name two entries share matches neither. A single entry is refused
	 * when its type is not one imports take or its size is 0 or over the
	 * CV size limit, as declared in the zip (the bytes are counted again
	 * when the file is read).
	 *
	 * @param array<string, mixed> $data A normalised row ({@see AtsColumnMap::normalise()}).
	 * @return array{status: string, index: int, why: string}
	 */
	public function match( array $data ) {
		$result = array(
			'status' => self::NONE,
			'index'  => -1,
			'why'    => '',
		);
		// The cell as the CSV holds it ({@see AtsColumnMap::normalise()}), not
		// the display value, which has had spaces collapsed and tags removed.
		$cell = isset( $data['cv_file_raw'] ) ? (string) $data['cv_file_raw'] : ( isset( $data['cv_file'] ) ? (string) $data['cv_file'] : '' );
		$cell = trim( self::normalise_name( $cell ) );
		if ( '' === $cell ) {
			return $result;
		}
		$result['status'] = self::MISSING;
		$name             = (string) substr( $cell, (int) strrpos( '/' . $cell, '/' ) );
		if ( self::PRESET_WORKABLE === $this->preset ) {
			$job = isset( $data['job_external_id'] ) ? (string) $data['job_external_id'] : '';
			$id  = isset( $data['external_id'] ) ? (string) $data['external_id'] : '';
			if ( '' === $job || '' === $id || $name !== $cell || false !== strpos( $job . $id, '/' ) ) {
				return $result;
			}
			$key = self::workable_key( $job, $id, $name );
		} else {
			$key = self::generic_key( $name );
		}
		if ( ! isset( $this->keys[ $key ] ) ) {
			return $result;
		}
		if ( isset( $this->shared[ $key ] ) ) {
			$result['status'] = self::AMBIGUOUS;
			return $result;
		}
		$result['index'] = $this->keys[ $key ];
		if ( isset( $this->contested[ $result['index'] ] ) ) {
			$result['status'] = self::AMBIGUOUS;
			$result['why']    = 'rows';
			return $result;
		}
		$result['status'] = self::REFUSED;
		$entry            = (string) self::normalise_name( (string) $this->zip->getNameIndex( $result['index'] ) );
		$ext              = strtolower( pathinfo( $entry, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, AbstractSource::allowed_cv_extensions(), true ) ) {
			$result['why'] = 'type';
			return $result;
		}
		$stat = $this->zip->statIndex( $result['index'] );
		$max  = AbstractSource::max_cv_bytes();
		if ( ! is_array( $stat ) || (int) $stat['size'] <= 0 || ( $max > 0 && (int) $stat['size'] > $max ) ) {
			$result['why'] = 'size';
			return $result;
		}
		$result['status'] = self::MATCHED;

		return $result;
	}

	/**
	 * The file name of an entry, without its folders, as the zip spells it.
	 * For the name a stored CV shows, never for a path.
	 *
	 * @param int $i Entry index.
	 * @return string
	 */
	public function entry_basename( $i ) {
		$name  = self::normalise_name( (string) $this->zip->getNameIndex( (int) $i ) );
		$parts = explode( '/', $name );

		return (string) end( $parts );
	}

	/**
	 * Stream one entry into a new file, never trusting what the zip says
	 * about its size.
	 *
	 * The bytes are counted as they are written, and the read stops (and the
	 * caller deletes the file) the moment they pass the site's CV size limit
	 * or {@see MAX_RATIO} times the compressed bytes the zip holds for the
	 * entry. The compressed size is what libzip reads from the file, so a
	 * header that lies about the uncompressed size cannot raise either
	 * limit. A stream that ends with a size or checksum other than the
	 * header's is a damaged entry. The entry is addressed by its index (an
	 * entry name is never a path), and `$dest` is a path this import made.
	 *
	 * @param int    $i    Entry index ({@see match()}).
	 * @param string $dest A new path in protected storage.
	 * @return string '' when the file was written whole, else `size` (over the CV size limit), `ratio` (compressed more than 100 to 1), `read` (the entry cannot be read or is damaged) or `storage` (the copy cannot be written).
	 */
	public function extract( $i, $dest ) {
		$i    = (int) $i;
		$stat = $this->zip->statIndex( $i );
		if ( ! is_array( $stat ) ) {
			return 'read';
		}
		$stream = null;
		if ( method_exists( $this->zip, 'getStreamIndex' ) ) {
			$stream = $this->zip->getStreamIndex( $i );
		} else {
			// PHP 7.4 has no getStreamIndex(): ask by name, and make sure the
			// name is this entry's (a zip may repeat a name).
			$name   = (string) $this->zip->getNameIndex( $i );
			$stream = $i === $this->zip->locateName( $name ) ? $this->zip->getStream( $name ) : false;
		}
		if ( ! is_resource( $stream ) ) {
			return 'read';
		}
		$max     = AbstractSource::max_cv_bytes();
		$allowed = self::MAX_RATIO * max( 1, (int) $stat['comp_size'] );
		$total   = 0;
		$hash    = hash_init( 'crc32b' );
		$code    = '';
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streaming one zip entry into a new private file in protected storage; WP_Filesystem has no chunked copy.
		$out = AtsZip::create( $dest ) ? fopen( $dest, 'wb' ) : false;
		if ( false === $out ) {
			fclose( $stream );
			return 'storage';
		}
		while ( ! feof( $stream ) ) {
			$bytes = fread( $stream, self::READ_BYTES );
			if ( false === $bytes ) {
				$code = 'read';
				break;
			}
			if ( '' === $bytes ) {
				continue;
			}
			$total += strlen( $bytes );
			if ( $max > 0 && $total > $max ) {
				$code = 'size';
				break;
			}
			if ( $total > $allowed ) {
				$code = 'ratio';
				break;
			}
			hash_update( $hash, $bytes );
			if ( strlen( $bytes ) !== fwrite( $out, $bytes ) ) {
				$code = 'storage';
				break;
			}
		}
		fclose( $stream );
		$closed = fclose( $out );
		// phpcs:enable
		if ( '' !== $code ) {
			return $code;
		}
		if ( ! $closed ) {
			return 'storage';
		}
		if ( $total !== (int) $stat['size'] || hash_final( $hash ) !== sprintf( '%08x', (int) $stat['crc'] ) ) {
			return 'read';
		}

		return '';
	}

	/**
	 * The `<job_id>/<id>/<download>` of a Workable CV path, under any
	 * leading folders; null for any other path.
	 *
	 * @param string[] $parts Normalised name parts.
	 * @return array{0: string, 1: string, 2: string}|null
	 */
	private static function workable_tail( array $parts ) {
		$n = count( $parts );
		if ( $n < self::WORKABLE_DEPTH || self::WORKABLE_ROOT !== $parts[ $n - 5 ] || self::WORKABLE_LEAF !== $parts[ $n - 2 ] ) {
			return null;
		}

		return array( $parts[ $n - 4 ], $parts[ $n - 3 ], $parts[ $n - 1 ] );
	}
}
