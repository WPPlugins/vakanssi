<?php
/**
 * The CV files an imported plugin leaves in its own uploads folder.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import;

use Vakanssi\Database\Repositories\FileRepository;
use Vakanssi\Security\ProtectedStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds, sorts and deletes the files an old hiring plugin keeps after its
 * applications were imported.
 *
 * The importer only copies a CV ({@see Sources\AbstractSource::import_local_file()}),
 * so the original stays in the old plugin's uploads folder, which a web server
 * may serve to anyone with the link. Once a source's import is done, every file
 * in that folder is sorted into one of two groups:
 *
 * - copied: its sha256 equals a `vakanssi_files.hash` whose stored file
 *   resolves in protected storage and re-hashes to the same value on disk.
 * - uncopied: everything else. Refused or skipped files, files the importer
 *   never saw, and CVs whose Vakanssi copy is gone (the retention purge, an
 *   erasure) or changed.
 *
 * A PDF and the preview images WordPress made of it are one unit: a preview
 * takes its PDF's group and is deleted with it. Only the source's own folder
 * is read; symlinks are never followed or deleted.
 */
final class LegacyFiles {

	/**
	 * Files hashed and looked up per batch.
	 */
	const BATCH_SIZE = 25;

	/**
	 * Most entries the quick count reads in one folder; past this it says "more".
	 */
	const COUNT_LIMIT = ProtectedStorage::PREVIOUS_COUNT_LIMIT;

	/**
	 * Most paths a list shows before a "+N more" line.
	 */
	const LIST_LIMIT = 50;

	/**
	 * Transient prefix for the cached count and summary.
	 */
	const CACHE_PREFIX = 'vakanssi_legacy_files_';

	/**
	 * How long a cached count or summary is kept.
	 */
	const CACHE_TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * The two groups.
	 */
	const GROUP_COPIED   = 'copied';
	const GROUP_UNCOPIED = 'uncopied';

	/**
	 * A preview WordPress generates from a PDF: `<name>-pdf.jpg`, with core's
	 * numeric suffix for a taken name, an image-size suffix, and the WebP or
	 * AVIF output a site may choose.
	 */
	const PREVIEW_PATTERN = '/^(.+)-pdf(?:-\d+)?(?:-\d+x\d+)?\.(?:jpe?g|png|webp|avif)$/i';

	/**
	 * Guard files a plugin keeps in its folder. Dotfiles (`.htaccess`) are
	 * skipped by name already.
	 */
	const GUARD_NAMES = array( 'index.php', 'index.html' );

	/**
	 * Most units one {@see check()} step sorts. Sorting hashes each file and
	 * its stored copy, so one request never hashes an unbounded number of
	 * files. Tests lower it.
	 *
	 * @var int
	 */
	public static $step_units = 200;

	/**
	 * Most bytes of old files one {@see check()} step sorts (at least one
	 * unit always goes). Tests lower it.
	 *
	 * @var int
	 */
	public static $step_bytes = 209715200;

	/**
	 * Protected storage.
	 *
	 * @var ProtectedStorage
	 */
	private $storage;

	/**
	 * Files repository.
	 *
	 * @var FileRepository
	 */
	private $files;

	/**
	 * Constructor.
	 *
	 * @param ProtectedStorage|null $storage Protected storage.
	 * @param FileRepository|null   $files   Files repository.
	 */
	public function __construct( ?ProtectedStorage $storage = null, ?FileRepository $files = null ) {
		$this->storage = $storage ? $storage : new ProtectedStorage();
		$this->files   = $files ? $files : new FileRepository();
	}

	/**
	 * Sources whose import is done and whose uploads folder still exists,
	 * keyed by source key. Read from the saved import state, not from source
	 * detection: detection needs an untrashed old job, and trashing those must
	 * not hide the cleanup.
	 *
	 * @return array<string, Sources\SourceInterface>
	 */
	public function review_sources() {
		$found = array();
		foreach ( SourceRegistry::sources() as $key => $source ) {
			if ( self::import_done( (string) $key ) && array() !== $this->folders( (string) $key ) ) {
				$found[ (string) $key ] = $source;
			}
		}

		return $found;
	}

	/**
	 * Sources that still have files in their folder, with the quick count.
	 *
	 * @return array<string, array{label: string, count: int, more: bool}>
	 */
	public function pending() {
		$found = array();
		foreach ( $this->review_sources() as $key => $source ) {
			$count = $this->quick_count( $key );
			if ( $count['count'] > 0 ) {
				$found[ $key ] = array(
					'label' => $source->label(),
					'count' => $count['count'],
					'more'  => $count['more'],
				);
			}
		}

		return $found;
	}

	/**
	 * One plain-text sentence for a pending source (notice, Site Health,
	 * Tools > Status). Not escaped.
	 *
	 * @param array{label: string, count: int, more: bool} $row A {@see pending()} row.
	 * @return string
	 */
	public static function pending_message( array $row ) {
		return sprintf(
			/* translators: 1: plugin name, 2: number of files. */
			_n( '%1$s still keeps %2$s CV file in its uploads folder, which your web server may serve to anyone with the link. Delete it in Tools > Import, then deactivate %1$s.', '%1$s still keeps %2$s CV files in its uploads folder, which your web server may serve to anyone with the link. Delete them in Tools > Import, then deactivate %1$s.', (int) $row['count'], 'vakanssi' ),
			(string) $row['label'],
			self::count_label( $row )
		);
	}

	/**
	 * A count for display: "1,000+" when the quick count stopped early.
	 *
	 * @param array{count: int, more: bool} $row Count.
	 * @return string
	 */
	public static function count_label( array $row ) {
		return number_format_i18n( (int) $row['count'] ) . ( empty( $row['more'] ) ? '' : '+' );
	}

	/**
	 * Why a source's files may not be deleted now, or '' when they may.
	 * Checked before every batch.
	 *
	 * @param string $source_key Source key.
	 * @return string Error code.
	 */
	public static function blocker( $source_key ) {
		$source = SourceRegistry::get( (string) $source_key );
		if ( null === $source || ! method_exists( $source, 'legacy_upload_dirs' ) ) {
			return 'unknown_source';
		}
		if ( ! self::import_done( (string) $source_key ) ) {
			return 'import_not_done';
		}
		// With no usable storage folder no copy can be checked, so "no copy"
		// would be a guess about files that may well have one.
		if ( ! ( new ProtectedStorage() )->has_valid_location() ) {
			return 'storage_invalid';
		}

		// An application the import has not reached has a CV with no copy
		// yet. Same query the import's own cursor uses.
		$state = ( new ImportRunner() )->state( (string) $source_key );
		$after = isset( $state['apps_cursor'] ) ? (int) $state['apps_cursor'] : 0;
		if ( array() !== SourceRegistry::post_ids_after( $source->applications_post_type(), $after, 1 ) ) {
			return 'new_applications';
		}

		return '';
	}

	/**
	 * Whether a source's saved import state says it finished.
	 *
	 * @param string $source_key Source key.
	 * @return bool
	 */
	public static function import_done( $source_key ) {
		$state = ( new ImportRunner() )->state( (string) $source_key );

		return isset( $state['phase'] ) && 'done' === $state['phase'];
	}

	/**
	 * Forget the cached count of a source, and with $summary its summary too.
	 * A delete forgets the count after every batch and the summary only when
	 * the run ends, so a run never rebuilds the summary once per batch.
	 *
	 * @param string $source_key Source key.
	 * @param bool   $summary    Also forget the summary.
	 * @return void
	 */
	public static function forget( $source_key, $summary = true ) {
		delete_transient( self::CACHE_PREFIX . 'count_' . $source_key );
		if ( $summary ) {
			delete_option( self::summary_store( $source_key ) );
		}
	}

	/**
	 * Option prefix of a check's running result ({@see check()}). Under the
	 * `vakanssi_import_` prefix uninstall removes.
	 */
	const CHECK_PREFIX = 'vakanssi_import_check_';

	/**
	 * Option holding the block's summary of a source.
	 *
	 * @param string $source_key Source key.
	 * @return string
	 */
	public static function summary_store( $source_key ) {
		return self::CHECK_PREFIX . $source_key;
	}

	/**
	 * The source's upload folders that exist and may be read: not a link,
	 * strictly inside uploads, and neither holding nor inside any folder
	 * Vakanssi keeps stored files in.
	 *
	 * @param string $source_key Source key.
	 * @return array<int, string> Real paths.
	 */
	public function folders( $source_key ) {
		$source = SourceRegistry::get( (string) $source_key );
		if ( null === $source || ! method_exists( $source, 'legacy_upload_dirs' ) ) {
			return array();
		}

		$uploads = wp_upload_dir( null, false );
		$base    = empty( $uploads['basedir'] ) ? false : realpath( (string) $uploads['basedir'] );
		// Every folder Vakanssi resolves stored files from: the current one and
		// the previous ones. A source folder overlapping any of them is skipped.
		$storage = array();
		foreach ( array_merge( array( (string) $this->storage->base_dir() ), $this->storage->lookup_dirs() ) as $dir ) {
			$real = realpath( (string) $dir );
			if ( false !== $real ) {
				$storage[] = $real;
			}
		}
		$found = array();
		foreach ( (array) $source->legacy_upload_dirs() as $dir ) {
			$dir  = untrailingslashit( (string) $dir );
			$real = '' === $dir || is_link( $dir ) ? false : realpath( $dir );
			// Only a real folder strictly inside uploads: never uploads itself.
			if ( false === $real || false === $base || ! is_dir( $real ) || 0 !== strpos( $real, $base . '/' ) ) {
				continue;
			}
			foreach ( $storage as $own ) {
				if ( 0 === strpos( $own . '/', $real . '/' ) || 0 === strpos( $real . '/', $own . '/' ) ) {
					continue 2;
				}
			}
			$found[] = $real;
		}

		return $found;
	}

	/**
	 * Every unit (a file, plus the previews of a PDF) in a source's folders,
	 * keyed and sorted by the file's real path.
	 *
	 * @param string $source_key Source key.
	 * @param int    $limit      Most entries to read per folder (0: all).
	 * @param bool   $more       Set to true when the limit cut the read short.
	 * @return array<string, array{path: string, previews: array<int, string>}>
	 */
	public function units( $source_key, $limit = 0, &$more = false ) {
		$more  = false;
		$paths = array();
		foreach ( $this->folders( $source_key ) as $folder ) {
			$cut   = false;
			$paths = array_merge( $paths, self::scan( $folder, (int) $limit, $cut ) );
			$more  = $more || $cut;
		}

		return $this->group_units( $paths );
	}

	/**
	 * Count units without hashing anything, for the notices. Cached until the
	 * import finishes again, the source gains an application, or
	 * {@see CACHE_TTL} passes.
	 *
	 * @param string $source_key Source key.
	 * @return array{count: int, more: bool}
	 */
	public function quick_count( $source_key ) {
		$name        = self::CACHE_PREFIX . 'count_' . $source_key;
		$fingerprint = self::fingerprint( $source_key );
		$cached      = get_transient( $name );
		if ( is_array( $cached ) && isset( $cached['fp'], $cached['count'] ) && $fingerprint === $cached['fp'] ) {
			return array(
				'count' => (int) $cached['count'],
				'more'  => ! empty( $cached['more'] ),
			);
		}

		$more  = false;
		$count = array(
			'count' => count( $this->units( $source_key, self::COUNT_LIMIT, $more ) ),
			'more'  => $more,
		);
		set_transient( $name, array( 'fp' => $fingerprint ) + $count, self::CACHE_TTL );

		return $count;
	}

	/**
	 * Sort the next bounded step of a source's units and keep the running
	 * result in a non-autoloaded option (a transient can vanish from a
	 * persistent object cache, or not fit in it, and the check would restart
	 * from the first file on every load): how many are copied, every uncopied path with its
	 * hash, and how many imported CVs sit elsewhere in uploads. One step sorts
	 * at most {@see $step_units} units or {@see $step_bytes} bytes, so a large
	 * folder is sorted over several requests ("Checking old CV files").
	 *
	 * @param string $source_key Source key.
	 * @param string $store      Option holding the running result.
	 * @param bool   $restart    Start again from the first file.
	 * @return array{fp: string, time: int, cursor: string, checked: int, total: int, copied: int, uncopied: array<string, string>, elsewhere: int, done: bool, resumed: bool}
	 *         `resumed`: this call went on from a saved result.
	 */
	public function check( $source_key, $store, $restart = false ) {
		$fingerprint = self::fingerprint( $source_key );
		$state       = $restart ? false : get_option( $store );
		$resumed     = is_array( $state ) && isset( $state['fp'], $state['time'], $state['cursor'], $state['uncopied'] )
			&& $fingerprint === $state['fp'] && time() - (int) $state['time'] < self::CACHE_TTL;
		if ( ! $resumed ) {
			$state = array(
				'time'      => time(),
				'fp'        => $fingerprint,
				'cursor'    => '',
				'checked'   => 0,
				'total'     => 0,
				'copied'    => 0,
				'uncopied'  => array(),
				'elsewhere' => $this->elsewhere_count( $source_key ),
				'done'      => false,
			);
		}
		$state['resumed'] = $resumed;
		if ( $state['done'] ) {
			return $state;
		}

		$step  = array();
		$left  = 0;
		$bytes = 0;
		foreach ( $this->units( $source_key ) as $key => $unit ) {
			if ( '' !== $state['cursor'] && strcmp( (string) $key, $state['cursor'] ) <= 0 ) {
				continue;
			}
			++$left;
			$size = (int) wp_filesize( $unit['path'] );
			if ( array() !== $step && ( count( $step ) >= self::$step_units || $bytes + $size > self::$step_bytes ) ) {
				continue;
			}
			$step[ $key ] = $unit;
			$bytes       += $size;
		}
		$state['total'] = $state['checked'] + $left;

		foreach ( array_chunk( $step, self::BATCH_SIZE, true ) as $chunk ) {
			foreach ( $this->classify( $chunk ) as $key => $row ) {
				if ( self::GROUP_COPIED === $row['group'] ) {
					++$state['copied'];
				} else {
					$state['uncopied'][ (string) $key ] = $row['hash'];
				}
				++$state['checked'];
				$state['cursor'] = (string) $key;
			}
		}
		$state['done'] = count( $step ) === $left;
		update_option( $store, $state, false );
		// The database row is the record: a persistent object cache that
		// cannot hold a large value must not answer the next read with an
		// older one.
		wp_cache_delete( $store, 'options' );

		return $state;
	}

	/**
	 * What a screen shows of a {@see check()} result.
	 *
	 * @param array<string, mixed> $state Check result.
	 * @return array{copied: int, uncopied: int, uncopied_paths: array<int, string>, elsewhere: int}
	 */
	public function view( array $state ) {
		return array(
			'copied'         => (int) $state['copied'],
			'uncopied'       => count( $state['uncopied'] ),
			'uncopied_paths' => array_map( array( $this, 'display_path' ), array_slice( array_keys( $state['uncopied'] ), 0, self::LIST_LIMIT ) ),
			'elsewhere'      => (int) $state['elsewhere'],
		);
	}

	/**
	 * One string standing for a set of uncopied files: their count and a hash
	 * of their sorted paths and hashes. What the person confirmed is bound to
	 * it.
	 *
	 * @param array<string, string> $uncopied Path => hash.
	 * @return string
	 */
	public static function set_fingerprint( array $uncopied ) {
		ksort( $uncopied, SORT_STRING );
		$lines = array();
		foreach ( $uncopied as $path => $hash ) {
			$lines[] = $path . "\t" . $hash;
		}

		return count( $uncopied ) . ':' . hash( 'sha256', implode( "\n", $lines ) );
	}

	/**
	 * Delete the next batch of one group's units after a cursor.
	 *
	 * The cursor is the last unit path processed, so a deletion can never make
	 * the walk skip a file, and a batch full of the other group still moves the
	 * cursor on. Every unit is sorted again here (never from a cache) and
	 * checked once more just before its file is deleted.
	 *
	 * @param string                     $source_key Source key.
	 * @param string                     $group      GROUP_COPIED or GROUP_UNCOPIED.
	 * @param string                     $after      Cursor: the last path processed ('' to start).
	 * @param int                        $limit      Units per batch.
	 * @param array<string, string>|null $confirmed Uncopied run only: the paths
	 *                                              (with their hashes) the
	 *                                              person confirmed. Nothing
	 *                                              outside it is deleted.
	 * @return array{deleted: int, kept: int, cursor: string, done: bool}
	 */
	public function delete_batch( $source_key, $group, $after, $limit = self::BATCH_SIZE, $confirmed = null ) {
		$result = array(
			'deleted' => 0,
			'kept'    => 0,
			'cursor'  => (string) $after,
			'done'    => true,
		);

		$batch = array();
		foreach ( $this->units( $source_key ) as $key => $unit ) {
			if ( '' !== (string) $after && strcmp( (string) $key, (string) $after ) <= 0 ) {
				continue;
			}
			if ( count( $batch ) >= max( 1, (int) $limit ) ) {
				$result['done'] = false;
				break;
			}
			$batch[ $key ] = $unit;
		}
		if ( array() === $batch ) {
			return $result;
		}

		$folders = $this->folders( $source_key );
		foreach ( $this->classify( $batch ) as $key => $row ) {
			$result['cursor'] = (string) $key;
			if ( $group !== $row['group'] ) {
				continue;
			}
			if ( is_array( $confirmed ) ) {
				if ( ! isset( $confirmed[ $key ] ) ) {
					continue;
				}
				if ( ! hash_equals( (string) $confirmed[ $key ], $row['hash'] ) ) {
					++$result['kept'];
					continue;
				}
			}
			if ( $this->delete_unit( $batch[ $key ], $row['hash'], $folders ) ) {
				++$result['deleted'];
			} else {
				++$result['kept'];
			}
		}

		return $result;
	}

	/**
	 * A unit's path as the site owner knows it: the folder name and the path
	 * inside it, e.g. `jobpost/2026/11/cv.pdf`.
	 *
	 * @param string $path Real path.
	 * @return string
	 */
	public function display_path( $path ) {
		$uploads = wp_upload_dir( null, false );
		$base    = empty( $uploads['basedir'] ) ? false : realpath( (string) $uploads['basedir'] );
		if ( false !== $base && 0 === strpos( (string) $path, $base . '/' ) ) {
			return substr( (string) $path, strlen( $base ) + 1 );
		}

		return basename( (string) $path );
	}

	/**
	 * Sort units into the two groups.
	 *
	 * @param array<string, array{path: string, previews: array<int, string>}> $units Units.
	 * @return array<string, array{group: string, hash: string}>
	 */
	private function classify( array $units ) {
		$sorted = array();
		$hashes = array();
		foreach ( $units as $key => $unit ) {
			$hash           = self::hash_of( $unit['path'] );
			$sorted[ $key ] = array(
				'group' => self::GROUP_UNCOPIED,
				'hash'  => $hash,
			);
			if ( '' !== $hash ) {
				$hashes[ $hash ] = $hash;
			}
		}
		if ( array() === $hashes || ! $this->storage->has_valid_location() ) {
			return $sorted;
		}

		$verified = array();
		foreach ( array_chunk( array_values( $hashes ), self::BATCH_SIZE ) as $chunk ) {
			foreach ( $this->files->paths_for_hashes( $chunk ) as $hash => $stored_paths ) {
				$verified[ $hash ] = $this->has_verified_copy( (string) $hash, $stored_paths );
			}
		}

		foreach ( $sorted as $key => $row ) {
			if ( '' !== $row['hash'] && ! empty( $verified[ $row['hash'] ] ) ) {
				$sorted[ $key ]['group'] = self::GROUP_COPIED;
			}
		}

		return $sorted;
	}

	/**
	 * Whether one of the stored files for a hash exists in protected storage
	 * and still has those bytes.
	 *
	 * @param string             $hash         Expected sha256.
	 * @param array<int, string> $stored_paths Stored relative paths.
	 * @return bool
	 */
	private function has_verified_copy( $hash, array $stored_paths ) {
		foreach ( $stored_paths as $stored ) {
			$real = $this->storage->resolve_path( (string) $stored );
			if ( false !== $real && hash_equals( $hash, self::hash_of( $real ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Delete one unit after checking it again: still a regular file inside the
	 * folder, not a link, and still the bytes it was sorted by. Previews go
	 * only once their PDF is gone.
	 *
	 * @param array{path: string, previews: array<int, string>} $unit    Unit.
	 * @param string                                            $hash    Hash it was sorted by ('' for none).
	 * @param array<int, string>                                $folders Real folder paths.
	 * @return bool Whether the file is gone.
	 */
	private function delete_unit( array $unit, $hash, array $folders ) {
		$path = (string) $unit['path'];
		if ( ! self::deletable( $path, $folders ) ) {
			return false;
		}
		if ( '' !== $hash && ! hash_equals( $hash, self::hash_of( $path ) ) ) {
			return false;
		}

		wp_delete_file( $path );
		clearstatcache( true, $path );
		if ( file_exists( $path ) ) {
			return false;
		}

		foreach ( $unit['previews'] as $preview ) {
			if ( self::deletable( (string) $preview, $folders ) ) {
				wp_delete_file( (string) $preview );
			}
		}

		return true;
	}

	/**
	 * Whether a path is a regular file, not a link, inside one of the folders.
	 *
	 * @param string             $path    Path.
	 * @param array<int, string> $folders Real folder paths.
	 * @return bool
	 */
	private static function deletable( $path, array $folders ) {
		clearstatcache( true, $path );
		if ( is_link( $path ) || ! is_file( $path ) || realpath( $path ) !== $path ) {
			return false;
		}
		foreach ( $folders as $folder ) {
			if ( 0 === strpos( $path, $folder . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Regular files under a folder, recursively, never through a link and
	 * never above the folder. Guard files and dotfiles are left out.
	 *
	 * @param string $folder Real folder path.
	 * @param int    $limit  Most entries to read (0: all).
	 * @param bool   $more   Set to true when the limit cut the read short.
	 * @return array<int, string> Real paths.
	 */
	private static function scan( $folder, $limit, &$more ) {
		$more    = false;
		$found   = array();
		$stack   = array( $folder );
		$visited = 0;
		while ( array() !== $stack ) {
			$dir     = array_pop( $stack );
			$entries = is_readable( $dir ) ? scandir( $dir ) : false;
			if ( false === $entries ) {
				continue;
			}
			foreach ( $entries as $name ) {
				if ( '.' === substr( (string) $name, 0, 1 ) || in_array( $name, self::GUARD_NAMES, true ) ) {
					continue;
				}
				$path = $dir . '/' . $name;
				if ( is_link( $path ) ) {
					continue;
				}
				if ( $limit > 0 && ++$visited > $limit ) {
					$more = true;
					return $found;
				}
				if ( is_dir( $path ) ) {
					$stack[] = $path;
				} elseif ( is_file( $path ) ) {
					$found[] = $path;
				}
			}
		}

		return $found;
	}

	/**
	 * Group paths into units. A preview joins its PDF only when the PDF's
	 * attachment metadata lists it (WordPress made it from that PDF); any
	 * other file, previews included, is its own unit, sorted by its own hash.
	 *
	 * @param array<int, string> $paths Real paths.
	 * @return array<string, array{path: string, previews: array<int, string>}>
	 */
	private function group_units( array $paths ) {
		$by_name = array();
		foreach ( $paths as $path ) {
			$by_name[ dirname( $path ) ][ strtolower( basename( $path ) ) ] = $path;
		}

		// Preview-shaped files next to a PDF of the matching name.
		$candidates = array();
		foreach ( $paths as $path ) {
			if ( 1 === preg_match( self::PREVIEW_PATTERN, basename( $path ), $match ) ) {
				$pdf = strtolower( $match[1] ) . '.pdf';
				if ( isset( $by_name[ dirname( $path ) ][ $pdf ] ) ) {
					$candidates[ $path ] = $by_name[ dirname( $path ) ][ $pdf ];
				}
			}
		}
		$listed = array() === $candidates ? array() : $this->listed_previews( array_values( array_unique( $candidates ) ) );

		$units    = array();
		$previews = array();
		foreach ( $paths as $path ) {
			if ( isset( $candidates[ $path ] ) && in_array( basename( $path ), isset( $listed[ $candidates[ $path ] ] ) ? $listed[ $candidates[ $path ] ] : array(), true ) ) {
				$previews[ $candidates[ $path ] ][] = $path;
				continue;
			}
			$units[ $path ] = array(
				'path'     => $path,
				'previews' => array(),
			);
		}
		foreach ( $previews as $pdf => $list ) {
			$units[ $pdf ]['previews'] = $list;
		}
		ksort( $units, SORT_STRING );

		return $units;
	}

	/**
	 * The preview file names each PDF's attachment metadata lists (`sizes`,
	 * and each size's `sources`), keyed by the PDF's real path. A PDF with no
	 * attachment lists none.
	 *
	 * @param array<int, string> $pdfs Real paths.
	 * @return array<string, array<int, string>>
	 */
	private function listed_previews( array $pdfs ) {
		global $wpdb;

		$by_relative = array();
		foreach ( $pdfs as $pdf ) {
			$by_relative[ $this->display_path( $pdf ) ] = $pdf;
		}

		$listed = array();
		foreach ( array_chunk( array_keys( $by_relative ), 100 ) as $chunk ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read-only lookup of attachment metadata by attached file, for files about to be sorted; must be fresh.
				$wpdb->prepare(
					"SELECT f.meta_value AS file, m.meta_value AS meta FROM %i f INNER JOIN %i m ON m.post_id = f.post_id AND m.meta_key = '_wp_attachment_metadata' WHERE f.meta_key = '_wp_attached_file' AND f.meta_value IN (" . implode( ', ', array_fill( 0, count( $chunk ), '%s' ) ) . ')',
					array_merge( array( $wpdb->postmeta, $wpdb->postmeta ), $chunk )
				),
				ARRAY_A
			);
			foreach ( (array) $rows as $row ) {
				$meta = maybe_unserialize( $row['meta'] );
				if ( ! isset( $by_relative[ (string) $row['file'] ] ) || ! is_array( $meta ) || ! isset( $meta['sizes'] ) || ! is_array( $meta['sizes'] ) ) {
					continue;
				}
				$pdf = $by_relative[ (string) $row['file'] ];
				foreach ( $meta['sizes'] as $size ) {
					if ( is_array( $size ) && isset( $size['file'] ) ) {
						$listed[ $pdf ][] = basename( (string) $size['file'] );
					}
					foreach ( isset( $size['sources'] ) && is_array( $size['sources'] ) ? $size['sources'] : array() as $source ) {
						if ( is_array( $source ) && isset( $source['file'] ) ) {
							$listed[ $pdf ][] = basename( (string) $source['file'] );
						}
					}
				}
			}
		}

		return $listed;
	}

	/**
	 * Imported CVs from this source that sit elsewhere in uploads (for example
	 * a media-library file attached to an old application). Counted only, to
	 * say so; never deleted.
	 *
	 * @param string $source_key Source key.
	 * @return int
	 */
	private function elsewhere_count( $source_key ) {
		global $wpdb;

		$source  = SourceRegistry::get( (string) $source_key );
		$uploads = wp_upload_dir( null, false );
		if ( null === $source || empty( $uploads['basedir'] ) ) {
			return 0;
		}

		$files = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read-only, bounded scan of the old plugin's attachment rows for one admin screen; the source plugin may be inactive, so no API of its own can answer.
			$wpdb->prepare(
				"SELECT m.meta_value FROM %i a INNER JOIN %i p ON p.ID = a.post_parent INNER JOIN %i m ON m.post_id = a.ID AND m.meta_key = '_wp_attached_file' WHERE a.post_type = 'attachment' AND p.post_type = %s LIMIT %d",
				array( $wpdb->posts, $wpdb->posts, $wpdb->postmeta, $source->applications_post_type(), self::COUNT_LIMIT )
			)
		);

		$folders = $this->folders( $source_key );
		$count   = 0;
		foreach ( (array) $files as $relative ) {
			$real = realpath( trailingslashit( (string) $uploads['basedir'] ) . ltrim( (string) $relative, '/' ) );
			if ( false === $real || ! is_file( $real ) ) {
				continue;
			}
			$inside = false;
			foreach ( $folders as $folder ) {
				$inside = $inside || 0 === strpos( $real, $folder . '/' );
			}
			if ( ! $inside ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * What a cached count depends on: the finished import and the number of
	 * source applications (a new one means a new CV file).
	 *
	 * @param string $source_key Source key.
	 * @return string
	 */
	private static function fingerprint( $source_key ) {
		$state  = ( new ImportRunner() )->state( (string) $source_key );
		$source = SourceRegistry::get( (string) $source_key );
		$apps   = null === $source ? 0 : SourceRegistry::count_posts_of_type( $source->applications_post_type() );

		return ( isset( $state['finished_at'] ) ? (int) $state['finished_at'] : 0 ) . ':' . $apps;
	}

	/**
	 * A file's sha256, or '' when it cannot be read.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function hash_of( $path ) {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return '';
		}
		$hash = hash_file( 'sha256', $path );

		return is_string( $hash ) ? $hash : '';
	}
}
