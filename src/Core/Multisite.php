<?php
/**
 * Multisite network lifecycle.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Core;

use Vakanssi\Database\Schema;
use Vakanssi\Security\ProtectedStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps per-site Vakanssi data from outliving the site it belongs to.
 *
 * Vakanssi stores candidate records in per-site custom tables
 * (`wp_<id>_vakanssi_*`) and CVs in a per-site protected directory. WordPress
 * only knows how to drop the tables IT created, so deleting a site left every
 * Vakanssi table — names, emails, cover letters, CV files — behind in the
 * database indefinitely. A network owner who deletes a site reasonably believes
 * its candidate data is gone; under GDPR that gap matters.
 *
 * Registered on every multisite request where the plugin is loaded. When the
 * plugin is only active on some sites, deletion cleanup depends on the plugin
 * being loaded in the context performing the delete — network activation makes
 * that unconditional.
 */
final class Multisite {

	/**
	 * The most deleted sites one Remove request handles ({@see purge_orphaned_sites()}).
	 */
	const PURGE_BATCH = 20;

	/**
	 * Seconds after which a Remove request starts no further deleted site.
	 */
	const PURGE_SECONDS = 20;

	/**
	 * Key of the network-wide lock a Remove or Stop tracking request holds
	 * ({@see vakanssi_lock_name()}, scoped to the network's base prefix).
	 */
	const PURGE_LOCK = 'orphans_purge';

	/**
	 * Sites being deleted in this request whose CVs could not all be removed
	 * ({@see delete_site_files()}), keyed by site id: their files table is
	 * left out of the tables WordPress drops ({@see drop_tables()}), so the
	 * names of the files left behind are not lost with the site. One entry
	 * per id, because a bulk delete removes several sites in one request.
	 *
	 * @var array<int, true>
	 */
	private $keep_files_table = array();

	/**
	 * Makes the storage object for a site being deleted; null makes a plain
	 * {@see ProtectedStorage}. A seam for tests (a constant cannot be
	 * redefined inside one process).
	 *
	 * @var callable|null
	 */
	private $storage_factory;

	/**
	 * Returns the current time in seconds (float); null uses microtime().
	 * A seam for tests of the time bound ({@see PURGE_SECONDS}).
	 *
	 * @var callable|null
	 */
	private $clock;

	/**
	 * @param callable|null $storage_factory See {@see $storage_factory}.
	 * @param callable|null $clock           See {@see $clock}.
	 */
	public function __construct( $storage_factory = null, $clock = null ) {
		$this->storage_factory = is_callable( $storage_factory ) ? $storage_factory : null;
		$this->clock           = is_callable( $clock ) ? $clock : null;
	}

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! is_multisite() ) {
			return;
		}

		add_filter( 'wpmu_drop_tables', array( $this, 'drop_tables' ), 10, 2 );
		// Priority 5: core's own wp_uninitialize_site() runs at 10 and drops the
		// site's tables, which the CV cleanup still needs to read.
		add_action( 'wp_uninitialize_site', array( $this, 'delete_site_files' ), 5 );
		add_action( 'wp_delete_site', array( $this, 'forget_kept_files_table' ) );
		// Priority 1: core's own wp_initialize_site() runs at 10 and creates the
		// new site's tables, after which its options table no longer tells a
		// brand-new site apart from a live one.
		add_action( 'wp_initialize_site', array( $this, 'drop_reused_id_leftovers' ), 1 );
	}

	/**
	 * Drop the Vakanssi tables a deleted site left under the id a new site is
	 * about to get.
	 *
	 * A site deleted where Vakanssi was not loaded keeps every
	 * `<prefix><id>_vakanssi_*` table. If a new site later gets the same id (a
	 * database that forgets its auto-increment counter on restart hands out the
	 * highest deleted id again), it would adopt those tables, and the old
	 * site's candidates, applications and CV records would show up as its own.
	 *
	 * Database only: no lock and no folder work, so the site-creation request
	 * stays short. Runs only for a site that has neither an options table nor
	 * its core tables yet (another install sharing this database under the
	 * same prefix has both), and drops only the table names the schema
	 * defines; any other `vakanssi_` table is left alone. A table that cannot
	 * be dropped is logged by name and the new site adopts it.
	 *
	 * A failed lookup skips the drop. The exception is wp_is_site_initialized(),
	 * which reads its own failed query as "not initialized"; it is asked only
	 * after the options-table lookup succeeded and found no table, which a live
	 * site or another install always has, so that answer exposes nothing.
	 *
	 * @param \WP_Site $site The site being initialized.
	 * @return void
	 */
	public function drop_reused_id_leftovers( $site ) {
		global $wpdb;

		if ( ! $site instanceof \WP_Site ) {
			return;
		}

		$blog_id = (int) $site->blog_id;
		if ( $blog_id <= 0 ) {
			return;
		}

		$prefix = $wpdb->get_blog_prefix( $blog_id );
		$known  = array();
		foreach ( Schema::known_table_names() as $name ) {
			$known[] = $prefix . 'vakanssi_' . $name;
		}

		// One query on every site creation; the rest only when it finds a leftover.
		$found = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix . 'vakanssi_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- lists the new site's leftover plugin tables; no WordPress API reports whether a table exists.
		if ( '' !== $wpdb->last_error || array() === array_intersect( $known, array_map( 'strval', (array) $found ) ) ) {
			return;
		}

		$options = $prefix . 'options';
		$exists  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $options ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- whether an options table already exists under this prefix; no WordPress API reports whether a table exists.
		if ( '' !== $wpdb->last_error || $options === (string) $exists ) {
			return;
		}

		if ( wp_is_site_initialized( $blog_id ) ) {
			return;
		}

		$suppress = $wpdb->suppress_errors( true );
		foreach ( $known as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- drops a deleted site's leftover plugin table before a new site takes its id; no WordPress API drops tables.
			if ( '' !== $wpdb->last_error ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- no other record survives a failure inside site creation; the table name only, never its contents.
				error_log( sprintf( 'vakanssi: could not drop %s, left by a deleted site whose id a new site now has.', $table ) );
			}
		}
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Add this plugin's per-site tables to the set WordPress drops when a site
	 * is deleted.
	 *
	 * @param string[] $tables  Table names WordPress will drop.
	 * @param int      $blog_id Id of the site being deleted.
	 * @return string[]
	 */
	public function drop_tables( $tables, $blog_id ) {
		global $wpdb;

		$tables  = (array) $tables;
		$blog_id = (int) $blog_id;

		if ( $blog_id <= 0 ) {
			return $tables;
		}

		// Build the prefix for the site being deleted rather than the current one:
		// this filter fires from the network admin, whose $wpdb->prefix is the
		// deleting site's, not the target's.
		$prefix = $wpdb->get_blog_prefix( $blog_id );

		// Every table the plugin has ever shipped, not just what this build
		// creates: a network that once ran a copy with more tables keeps each site's
		// extra tables (evaluations, candidate tags, ...), which hold candidate
		// data. Core drops each listed table with DROP TABLE IF EXISTS, so a
		// table this site never had costs nothing.
		foreach ( Schema::known_table_names() as $name ) {
			// Kept while CVs it names may still be on disk.
			if ( 'files' === $name && isset( $this->keep_files_table[ $blog_id ] ) ) {
				continue;
			}
			$tables[] = $prefix . 'vakanssi_' . $name;
		}

		return $tables;
	}

	/**
	 * Delete the stored CVs belonging to a site being deleted.
	 *
	 * Runs on `wp_uninitialize_site` at priority 5: after every
	 * `wp_validate_site_deletion` check has let the deletion go ahead, and
	 * before core's own `wp_uninitialize_site()` (priority 10) drops the
	 * site's tables. The purge needs them: a CV in a previous storage folder
	 * is deleted by the name the site's files table records, and
	 * `wp_delete_site` fires only after the tables are gone. Scoped by
	 * switching into the site, so ProtectedStorage resolves that site's own
	 * directory. Only fires for a real deletion, not when a site is archived
	 * or marked deleted.
	 *
	 * The site's files table is kept ({@see drop_tables()}), because it holds
	 * the names of CVs that may still be on disk, when anything survived,
	 * when the purge's `reason` is anything but `deleted` or `absent` (a
	 * folder that could not be classified, current or previous, keeps it
	 * even when `ok` is true), or, under VAKANSSI_STORAGE_DIR, when a file it
	 * names was found in no folder this site knows. A folder that was never
	 * created, with nothing left anywhere else, needs nothing kept.
	 *
	 * @param \WP_Site $site The site being deleted.
	 * @return void
	 */
	public function delete_site_files( $site ) {
		if ( ! $site instanceof \WP_Site ) {
			return;
		}

		$id = (int) $site->blog_id;
		switch_to_blog( $id );
		$storage = null !== $this->storage_factory ? call_user_func( $this->storage_factory ) : new ProtectedStorage();
		// Counted before the purge: afterwards a file it deleted is found
		// nowhere too.
		$missing = $storage->named_files_missing();
		$result  = $storage->delete_storage();
		restore_current_blog();

		$clean = in_array( $result['reason'], array( ProtectedStorage::OUTCOME_DELETED, ProtectedStorage::OUTCOME_ABSENT ), true );
		if ( (int) $result['remaining'] > 0 || ! $clean || $missing > 0 ) {
			$this->keep_files_table[ $id ] = true;
		}
	}

	/**
	 * Clear a deleted site's entry once WordPress has finished deleting it
	 * (`wp_delete_site` fires after the tables are dropped and the site's
	 * row is gone).
	 *
	 * @param \WP_Site $site The deleted site.
	 * @return void
	 */
	public function forget_kept_files_table( $site ) {
		if ( $site instanceof \WP_Site ) {
			unset( $this->keep_files_table[ (int) $site->blog_id ] );
		}
	}

	/**
	 * Whether the current user may see and act on deleted sites' leftovers:
	 * a super admin who can delete sites, on multisite. The one check for the
	 * list, every action, the notice, the status row and Site Health.
	 * `delete_sites` alone is not enough: it can be granted to a site role.
	 *
	 * @return bool
	 */
	public static function can_manage_orphans() {
		return is_multisite() && current_user_can( 'delete_sites' ) && is_super_admin();
	}

	/**
	 * The plugin tables left behind by sites that no longer exist. Read-only.
	 *
	 * A table counts only when its name is exactly
	 * `<base prefix><id>_vakanssi_<known table name>` and equals what
	 * `get_blog_prefix( id )` builds for it; any other suffix is ignored and
	 * never dropped. An id is left out (never touched) when it is the current
	 * site, the main site of any network, has a row in the blogs table or a
	 * site object, or has its options table: any of those means a site, or
	 * another install sharing the database, still uses that prefix. Any
	 * database error stops the detection with an error result and no list.
	 *
	 * @param bool $counts Count the candidates and files rows (for the list a
	 *                     super admin reviews); false leaves both null, for
	 *                     callers that need only which sites are listed.
	 * @return array{error: bool, sites: array<int, array{id: int, tables: array<int, string>, candidates: int|null, files: int|null, retry: bool}>}
	 *         `sites` keyed and sorted by id; `retry` is true when only the
	 *         files table is left (an earlier removal kept it).
	 */
	public function orphaned_sites( $counts = true ) {
		global $wpdb;

		$none = array(
			'error' => false,
			'sites' => array(),
		);
		if ( ! is_multisite() ) {
			return $none;
		}

		$failed     = array(
			'error' => true,
			'sites' => array(),
		);
		$known      = Schema::known_table_names();
		$base       = (string) $wpdb->base_prefix;
		$suppressed = $wpdb->suppress_errors( true );

		try {
			$wpdb->last_error = '';
			$tables           = self::column_of( $wpdb->query( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $base ) . '%' . $wpdb->esc_like( '_vakanssi_' ) . '%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- lists the plugin's per-site tables across the network; no WordPress API lists tables, and the answer must be fresh.
			if ( null === $tables ) {
				return $failed;
			}

			$names   = implode(
				'|',
				array_map(
					static function ( $name ) {
						return preg_quote( (string) $name, '/' );
					},
					$known
				)
			);
			$pattern = '/^' . preg_quote( $base, '/' ) . '([1-9][0-9]*)_vakanssi_(' . $names . ')\z/';
			$by_id   = array();
			foreach ( (array) $tables as $table ) {
				$table = (string) $table;
				if ( 1 !== preg_match( $pattern, $table, $match ) ) {
					continue;
				}
				$id = (int) $match[1];
				if ( $id <= 0 || $wpdb->get_blog_prefix( $id ) . 'vakanssi_' . $match[2] !== $table ) {
					continue;
				}
				$by_id[ $id ][] = $match[2];
			}

			unset( $by_id[ get_current_blog_id() ] );
			foreach ( get_networks( array( 'fields' => 'ids' ) ) as $network_id ) {
				unset( $by_id[ (int) get_main_site_id( (int) $network_id ) ] );
			}
			if ( '' !== $wpdb->last_error ) {
				return $failed;
			}

			foreach ( array_chunk( array_keys( $by_id ), 500 ) as $chunk ) {
				$live = self::column_of(
					$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- which of these ids still has a site row, read past the object cache (a cached "no site" must not let a live site's tables through).
						$wpdb->prepare(
							'SELECT blog_id FROM %i WHERE blog_id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')',
							array_merge( array( $wpdb->blogs ), $chunk )
						)
					)
				);
				if ( null === $live ) {
					return $failed;
				}
				foreach ( (array) $live as $id ) {
					unset( $by_id[ (int) $id ] );
				}
			}

			// Every site's options table, in one listing (one query per id
			// cost ~9 ms each on a 29,000-table database), looked up below.
			$options = array();
			if ( array() !== $by_id ) {
				$listed = self::column_of( $wpdb->query( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $base ) . '%' . $wpdb->esc_like( '_options' ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- which site ids still have an options table (a site, or another install sharing the database, uses the prefix); no WordPress API lists tables, and the answer must be fresh.
				if ( null === $listed ) {
					return $failed;
				}
				// Compared without letter case: on a server whose table names
				// ignore case, another install's `WP_5_options` is the same
				// table as `wp_5_options`. This can only keep more ids out.
				$options = array_flip( array_map( 'strtolower', $listed ) );
			}

			$sites = array();
			foreach ( $by_id as $id => $present ) {
				if ( null !== get_site( $id ) ) {
					continue;
				}
				if ( isset( $options[ strtolower( $wpdb->get_blog_prefix( $id ) . 'options' ) ] ) ) {
					continue;
				}

				$prefix  = $wpdb->get_blog_prefix( $id );
				$present = array_values( array_intersect( $known, $present ) );
				$rows    = array(
					'candidates' => null,
					'files'      => null,
				);
				foreach ( array_keys( $rows ) as $name ) {
					if ( $counts && in_array( $name, $present, true ) ) {
						$count = self::column_of( $wpdb->query( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $prefix . 'vakanssi_' . $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- row count of a deleted site's plugin table, for the list a super admin reviews; no WordPress API reads plugin tables, and it must be fresh.
						if ( null === $count ) {
							return $failed;
						}
						$rows[ $name ] = (int) reset( $count );
					}
				}

				$sites[ $id ] = array(
					'id'         => $id,
					'tables'     => $present,
					'candidates' => $rows['candidates'],
					'files'      => $rows['files'],
					'retry'      => array( 'files' ) === $present,
				);
			}
			ksort( $sites );

			return array(
				'error' => false,
				'sites' => $sites,
			);
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}

	/**
	 * Remove what deleted sites left behind: their CV folders, then their
	 * tables. Only ids that are both in $ids and found by a fresh
	 * {@see orphaned_sites()} are touched. Sites with more than a files table
	 * go first, then sites with only the files table left, each group by id;
	 * at most {@see PURGE_BATCH} sites or {@see PURGE_SECONDS} seconds per
	 * call, and the result says how many remain.
	 *
	 * Holds the network-wide lock for the whole call and releases it before
	 * returning, so a caller that redirects afterwards never leaves it held.
	 *
	 * @param array<int, int> $ids Site ids the super admin confirmed.
	 * @return array<string, mixed> See {@see run_purge()}; `busy` is true, and
	 *                              nothing was touched, when another cleanup
	 *                              holds the lock.
	 */
	public function purge_orphaned_sites( array $ids ) {
		return $this->locked(
			function () use ( $ids ) {
				return $this->run_purge( $ids, true );
			}
		);
	}

	/**
	 * {@see purge_orphaned_sites()} for every deleted site found, with no
	 * bound and no lock. For the network uninstall, which records nothing.
	 *
	 * @return array<string, mixed>
	 */
	public function purge_all_orphaned_sites() {
		return $this->run_purge( null, false );
	}

	/**
	 * Stop tracking a deleted site's kept files table: drop that table and
	 * nothing else, deleting no file. Only for an id in $ids that a fresh
	 * {@see orphaned_sites()} lists with nothing but its files table left,
	 * and only when, right before the drop, that is still all that is left,
	 * no site row exists for it and no options table does.
	 *
	 * @param array<int, int> $ids Site ids the super admin confirmed.
	 * @return array<string, mixed> `forgotten` (ids whose table was dropped),
	 *                              `skipped` (ids left alone because they
	 *                              changed), `failed` (ids left alone because
	 *                              of a database error), `error`, `busy`.
	 */
	public function forget_orphaned_sites( array $ids ) {
		return $this->locked(
			function () use ( $ids ) {
				global $wpdb;

				$result = array(
					'mode'      => 'forget',
					'busy'      => false,
					'error'     => false,
					'forgotten' => array(),
					'skipped'   => array(),
					'failed'    => array(),
				);

				$found = $this->orphaned_sites( false );
				if ( $found['error'] ) {
					$result['error'] = true;
					return $result;
				}

				foreach ( self::clean_ids( $ids ) as $id ) {
					if ( ! isset( $found['sites'][ $id ] ) || ! $found['sites'][ $id ]['retry'] ) {
						$result['skipped'][] = $id;
						continue;
					}
					$tables = $this->known_tables_of( $id );
					$gone   = null === $tables ? null : $this->still_deleted( $id );
					if ( null === $gone ) {
						$result['failed'][] = $id;
						continue;
					}
					if ( array( 'files' ) !== $tables || ! $gone ) {
						$result['skipped'][] = $id;
						continue;
					}

					$suppressed       = $wpdb->suppress_errors( true );
					$wpdb->last_error = '';
					$ran              = $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->get_blog_prefix( $id ) . 'vakanssi_files' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- drops a deleted site's kept files table on a super admin's confirmed request; no WordPress API drops plugin tables.
					$dropped          = false !== $ran && '' === $wpdb->last_error;
					$wpdb->suppress_errors( $suppressed );

					if ( $dropped ) {
						$result['forgotten'][] = $id;
					} else {
						$result['failed'][] = $id;
					}
				}

				return $result;
			}
		);
	}

	/**
	 * Why a deleted site whose files table was kept is still listed, from a
	 * read-only look at each folder its CVs may be in (the same folders and
	 * the same first checks {@see ProtectedStorage::purge_deleted_site_dir()}
	 * makes before it deletes anything). Nothing is deleted.
	 *
	 * @param int $id Id of the deleted site.
	 * @return array{reason: string, path: string, missing: int} `reason` is
	 *         `partial` (`path` is the first file or folder left that is not
	 *         one of the plugin's guard files), `guards` (only those are left
	 *         in the folder `path`), `guards_stuck` (the same, in a folder the
	 *         web server cannot write to), `unknown` (`path`, or the location
	 *         itself, cannot be checked), `unreadable` (its list of CV files
	 *         could not be read from the database), `missing` (`missing` CV
	 *         files it names are in no folder Vakanssi knows) or '' (no folder
	 *         holds anything; Remove drops the table).
	 */
	public function kept_reason( $id ) {
		$id      = (int) $id;
		$storage = $this->storage();
		$found   = ProtectedStorage::deleted_site_candidates( $id, $storage->deleted_site_context() );

		foreach ( $found['candidates'] as $candidate ) {
			$path = (string) $candidate['path'];
			if ( ! empty( $candidate['unknown'] ) || '' === $path || is_link( $path ) || ( 'previous' === $candidate['kind'] && is_link( dirname( $path ) ) ) ) {
				return self::reason( ProtectedStorage::OUTCOME_UNKNOWN, $path );
			}
			$class = $storage->classify_dir( $path, $id, ! empty( $candidate['strict_unmarked'] ) );
			if ( ProtectedStorage::OUTCOME_UNKNOWN === $class['outcome'] ) {
				return self::reason( ProtectedStorage::OUTCOME_UNKNOWN, '' !== $class['path'] ? $class['path'] : $path );
			}
			if ( ProtectedStorage::OUTCOME_OURS === $class['outcome'] ) {
				// What is actually left: the first entry that is not one of
				// the plugin's own guard files, or only those.
				$entries = is_readable( $path ) ? scandir( $path ) : false;
				if ( false === $entries ) {
					return self::reason( ProtectedStorage::OUTCOME_UNKNOWN, $path );
				}
				foreach ( array_diff( $entries, array( '.', '..' ), ProtectedStorage::GUARD_FILES ) as $entry ) {
					// A write probe the storage check left is one of the
					// plugin's own files too (as ProtectedStorage::delete_known() treats it).
					if ( 1 === preg_match( '/^\.probe-[0-9a-f]{16}\.tmp$/', $entry ) ) {
						continue;
					}
					return self::reason( ProtectedStorage::OUTCOME_PARTIAL, $path . '/' . $entry );
				}
				// Removing the files in it needs write access to the folder;
				// without it, Remove would leave them again.
				return self::reason( wp_is_writable( $path ) ? 'guards' : 'guards_stuck', $path );
			}
		}

		if ( ! $found['require_named'] ) {
			return self::reason( '', '' );
		}

		// No folder is the plugin's, so none holds a named file.
		$names = $this->stored_names( $id );
		if ( null === $names ) {
			return self::reason( 'unreadable', '' );
		}
		$missing = count( array_unique( array_filter( array_map( 'basename', $names ) ) ) );

		return $missing > 0 ? self::reason( 'missing', '', $missing ) : self::reason( '', '' );
	}

	/**
	 * One `failed` entry of {@see run_purge()}.
	 *
	 * @param int    $id      Site id.
	 * @param string $stage   `names`, `recheck` or `drop`.
	 * @param int    $dropped Tables dropped before the failure.
	 * @return array{id: int, stage: string, dropped: int}
	 */
	private static function failure( $id, $stage, $dropped = 0 ) {
		return array(
			'id'      => (int) $id,
			'stage'   => (string) $stage,
			'dropped' => (int) $dropped,
		);
	}

	/**
	 * One {@see kept_reason()} result.
	 *
	 * @param string $reason  Reason key.
	 * @param string $path    Path shown with it.
	 * @param int    $missing Named files found nowhere.
	 * @return array{reason: string, path: string, missing: int}
	 */
	private static function reason( $reason, $path, $missing = 0 ) {
		return array(
			'reason'  => (string) $reason,
			'path'    => (string) $path,
			'missing' => (int) $missing,
		);
	}

	/**
	 * Run $work under the network-wide lock ({@see PURGE_LOCK}). The lock is
	 * released in `finally`, before this returns.
	 *
	 * @param callable $work Returns the result array.
	 * @return array<string, mixed> $work's result, or `busy` when the lock is held.
	 */
	private function locked( $work ) {
		global $wpdb;

		$lock = vakanssi_lock_name( self::PURGE_LOCK, $wpdb->base_prefix );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- MySQL named lock (GET_LOCK) so two cleanups of deleted sites never run at once; no WordPress API takes a named lock, and a lock result is never cached.
			return array( 'busy' => true );
		}

		try {
			return call_user_func( $work );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- releases the named lock taken above; no WordPress API manages named locks.
		}
	}

	/**
	 * The purge itself ({@see purge_orphaned_sites()},
	 * {@see purge_all_orphaned_sites()}).
	 *
	 * Per site: every folder its CVs may be in is classified and, when it is
	 * the plugin's, deleted ({@see ProtectedStorage::purge_deleted_site_dir()});
	 * then, right before any table goes, its site row and options table are
	 * looked for once more (either present: nothing is dropped for it). When
	 * every folder is clean ({@see ProtectedStorage::deleted_site_verdict()})
	 * every known table goes, the files table last; otherwise every known
	 * table except the files table, and the site stays listed with the reason.
	 *
	 * @param array<int, int>|null $ids    Confirmed ids; null takes every one found.
	 * @param bool                 $capped Stop after PURGE_BATCH sites or PURGE_SECONDS.
	 * @return array{mode: string, busy: bool, error: bool, removed: array<int, int>, kept: array<int, array{id: int, reason: string, path: string, missing: int}>, live: array<int, int>, failed: array<int, int>, handled: int, remaining: int}
	 *         `failed`: `{id, stage, dropped}` for a site a database error
	 *         stopped. `names`: its CV names could not be read, so nothing was
	 *         deleted or dropped. `recheck`: the last look for a site row or
	 *         options table failed after the folder step, so the CV files that
	 *         step could delete are gone but no table was dropped. `drop`: a
	 *         DROP failed (or the read of which tables exist did) after the
	 *         folder step; `dropped` existing tables went before it, and the
	 *         files table was kept (it goes last).
	 */
	private function run_purge( $ids, $capped ) {
		global $wpdb;

		$result = array(
			'mode'      => 'remove',
			'busy'      => false,
			'error'     => false,
			'removed'   => array(),
			'kept'      => array(),
			'live'      => array(),
			'failed'    => array(),
			'handled'   => 0,
			'remaining' => 0,
		);

		$found = $this->orphaned_sites( false );
		if ( $found['error'] ) {
			$result['error'] = true;
			return $result;
		}

		$targets = array();
		foreach ( null === $ids ? array_keys( $found['sites'] ) : self::clean_ids( $ids ) as $id ) {
			if ( isset( $found['sites'][ $id ] ) ) {
				$targets[] = $found['sites'][ $id ];
			}
		}
		// New deletions (more than a files table) before retries, each by id.
		usort(
			$targets,
			static function ( $a, $b ) {
				if ( $a['retry'] !== $b['retry'] ) {
					return $a['retry'] ? 1 : -1;
				}
				return $a['id'] - $b['id'];
			}
		);

		$storage = $this->storage();
		$context = $storage->deleted_site_context();
		$start   = $this->now();
		$done    = 0;

		foreach ( $targets as $site ) {
			if ( $capped && ( $done >= self::PURGE_BATCH || $this->now() - $start >= self::PURGE_SECONDS ) ) {
				break;
			}
			++$done;

			$id    = (int) $site['id'];
			$known = in_array( 'files', $site['tables'], true ) ? $this->stored_names( $id ) : array();
			if ( null === $known ) {
				// The CV names could not be read: nothing is deleted or dropped
				// for this site, so the record of its files is not lost.
				$result['failed'][] = self::failure( $id, 'names' );
				continue;
			}
			$found_c = ProtectedStorage::deleted_site_candidates( $id, $context );
			$results = array();
			foreach ( $found_c['candidates'] as $candidate ) {
				$results[] = $storage->purge_deleted_site_dir( $candidate, $id, $known );
			}
			$verdict = ProtectedStorage::deleted_site_verdict( $results, $known, $found_c['require_named'] );

			// A site created with this id since the list was read (or another
			// install's site using the prefix) stops everything for it; so
			// does a database error while looking.
			$gone = $this->still_deleted( $id );
			if ( null === $gone ) {
				$result['failed'][] = self::failure( $id, 'recheck' );
				continue;
			}
			if ( ! $gone ) {
				$result['live'][] = $id;
				continue;
			}

			$dropped = $this->drop_orphan_tables( $id, $verdict['drop_files_table'] );
			if ( ! $dropped['ok'] ) {
				$result['failed'][] = self::failure( $id, 'drop', $dropped['dropped'] );
				continue;
			}

			if ( $verdict['drop_files_table'] ) {
				$result['removed'][] = $id;
			} else {
				$result['kept'][] = array(
					'id'      => $id,
					'reason'  => $verdict['missing'] > 0 ? 'missing' : (string) $verdict['reason'],
					'path'    => (string) $verdict['path'],
					'missing' => (int) $verdict['missing'],
				);
			}
		}

		$result['handled']   = $done;
		$result['remaining'] = count( $targets ) - $done;

		return $result;
	}

	/**
	 * Drop a deleted site's known tables: all of them with the files table
	 * last, or all but the files table. Stops at the first failed drop, so
	 * the files table is never dropped after another drop failed. A drop
	 * that did not run (wpdb::query() returned false, even with no error
	 * message) is a failed one. Which tables exist is read first, so
	 * `dropped` counts only tables that were there; when that read fails,
	 * nothing is dropped.
	 *
	 * @param int  $id         Id of the deleted site.
	 * @param bool $with_files Drop the files table too.
	 * @return array{ok: bool, dropped: int} Whether every drop succeeded, and
	 *         how many existing tables were removed before one failed.
	 */
	private function drop_orphan_tables( $id, $with_files ) {
		global $wpdb;

		$prefix = $wpdb->get_blog_prefix( (int) $id );
		$names  = array_values( array_diff( Schema::known_table_names(), array( 'files' ) ) );
		if ( $with_files ) {
			$names[] = 'files';
		}

		$present = $this->known_tables_of( $id );
		if ( null === $present ) {
			return array(
				'ok'      => false,
				'dropped' => 0,
			);
		}

		$suppressed = $wpdb->suppress_errors( true );
		$ok         = true;
		$dropped    = 0;
		foreach ( $names as $name ) {
			$wpdb->last_error = '';
			$ran              = $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $prefix . 'vakanssi_' . $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- drops a deleted site's plugin table (a known name under that site's prefix) on a super admin's confirmed request, or in the network uninstall; no WordPress API drops plugin tables.
			if ( false === $ran || '' !== $wpdb->last_error ) {
				$ok = false;
				break;
			}
			if ( in_array( $name, $present, true ) ) {
				++$dropped;
			}
		}
		$wpdb->suppress_errors( $suppressed );

		return array(
			'ok'      => $ok,
			'dropped' => $dropped,
		);
	}

	/**
	 * Whether the deleted site is still gone, read right before its tables
	 * are dropped: no row in the blogs table (read directly, past the object
	 * cache) and no options table.
	 *
	 * @param int $id Site id.
	 * @return bool|null Null on a database error.
	 */
	private function still_deleted( $id ) {
		global $wpdb;

		$suppressed       = $wpdb->suppress_errors( true );
		$wpdb->last_error = '';
		$rows             = self::column_of( $wpdb->query( $wpdb->prepare( 'SELECT blog_id FROM %i WHERE blog_id = %d', $wpdb->blogs, (int) $id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- re-read right before a drop whether a site now has this id; must not come from a cache.
		$wpdb->suppress_errors( $suppressed );
		if ( null === $rows ) {
			return null;
		}
		if ( array() !== $rows ) {
			return false;
		}

		$options = $this->options_table_exists( $id );

		return null === $options ? null : ! $options;
	}

	/**
	 * Whether `<prefix><id>_options` exists.
	 *
	 * @param int $id Site id.
	 * @return bool|null Null on a database error.
	 */
	private function options_table_exists( $id ) {
		global $wpdb;

		$table            = $wpdb->get_blog_prefix( (int) $id ) . 'options';
		$suppressed       = $wpdb->suppress_errors( true );
		$wpdb->last_error = '';
		$found            = self::column_of( $wpdb->query( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- whether a site's options table exists (a site, or another install sharing the database, still uses the prefix); no WordPress API answers it, and it must be fresh.
		$wpdb->suppress_errors( $suppressed );

		if ( null === $found ) {
			return null;
		}

		// Without letter case, as in orphaned_sites().
		return in_array( strtolower( $table ), array_map( 'strtolower', $found ), true );
	}

	/**
	 * Which known plugin tables exist for a site id, read now.
	 *
	 * @param int $id Site id.
	 * @return array<int, string>|null Logical names; null on a database error.
	 */
	private function known_tables_of( $id ) {
		global $wpdb;

		$prefix           = $wpdb->get_blog_prefix( (int) $id ) . 'vakanssi_';
		$suppressed       = $wpdb->suppress_errors( true );
		$wpdb->last_error = '';
		$tables           = self::column_of( $wpdb->query( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- which plugin tables a deleted site still has, read right before a drop; no WordPress API lists tables, and it must be fresh.
		$wpdb->suppress_errors( $suppressed );
		if ( null === $tables ) {
			return null;
		}

		$present = array();
		foreach ( Schema::known_table_names() as $name ) {
			if ( in_array( $prefix . $name, $tables, true ) ) {
				$present[] = $name;
			}
		}

		return $present;
	}

	/**
	 * The stored file names a deleted site's files table records.
	 *
	 * @param int $id Site id.
	 * @return array<int, string>|null Null on a database error.
	 */
	private function stored_names( $id ) {
		global $wpdb;

		$suppressed       = $wpdb->suppress_errors( true );
		$wpdb->last_error = '';
		$paths            = self::column_of( $wpdb->query( $wpdb->prepare( 'SELECT DISTINCT path FROM %i', $wpdb->get_blog_prefix( (int) $id ) . 'vakanssi_files' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the CV names a deleted site's files table records, read once before its folders are purged; no WordPress API reads plugin tables.
		$wpdb->suppress_errors( $suppressed );
		if ( null === $paths ) {
			return null;
		}

		return array_values( array_filter( $paths ) );
	}

	/**
	 * The first column of the query that just ran, or null when it did not
	 * answer: wpdb::query() returned false (a database error, or a query
	 * that never ran, such as one a `query` filter emptied, which sets no
	 * error and leaves the previous query's rows in place) or `last_error`
	 * is set. Most callers clear `last_error` first; where they do not, an
	 * error left by an earlier query also makes the answer unknown, which
	 * can only stop a step, never let one through. An unknown answer is
	 * never read as an empty one.
	 *
	 * @param int|bool $ran What wpdb::query() returned.
	 * @return array<int, string>|null
	 */
	private static function column_of( $ran ) {
		global $wpdb;

		if ( false === $ran || '' !== $wpdb->last_error ) {
			return null;
		}

		return array_map( 'strval', (array) $wpdb->get_col() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reads the rows of the query the caller just ran (no new query); nothing to cache.
	}

	/**
	 * Positive, unique ids.
	 *
	 * @param array<int, mixed> $ids Ids.
	 * @return array<int, int>
	 */
	private static function clean_ids( array $ids ) {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * The storage object the purge works with, for the current site.
	 *
	 * @return ProtectedStorage
	 */
	private function storage() {
		return null !== $this->storage_factory ? call_user_func( $this->storage_factory ) : new ProtectedStorage();
	}

	/**
	 * The current time in seconds.
	 *
	 * @return float
	 */
	private function now() {
		return null !== $this->clock ? (float) call_user_func( $this->clock ) : microtime( true );
	}
}
