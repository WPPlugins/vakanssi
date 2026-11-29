<?php
/**
 * Per-user state of an ATS candidate import.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Ats;

use Vakanssi\Modules\Import\ImportLock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One option per user, `vakanssi_import_ats_state_<user_id>`, inside the
 * `vakanssi_import_` prefix that uninstall removes
 * (Inventory::option_prefixes()). Not autoloaded.
 *
 * It holds where the upload is and how far the import got, never the rows:
 * the file name in protected storage, delimiter, size, header row, column
 * map, stage choices, time zone, cursor, totals and the check summary (job
 * titles and stage values, which are not about a person). The rows stay in
 * the stored file until the import ends or the upload is deleted.
 *
 * Keys: `phase` (uploaded | checked | importing | done), `file`, `report`,
 * `delimiter`, `bytes`, `created`, `touched`, `preset`, `headers`, `map`,
 * `data_offset`, `data_line`, `check`, `stage_map`, `timezone`, `retention`
 * (import | original), `cursor` (`offset`, `line`, `rows`), `totals`,
 * `report_fresh` (whether the import's report replaced the check's).
 *
 * The CV zip ({@see AtsZip}): `zip_part` (`file`, `total`, `client`,
 * `started`) while its chunks arrive, `zip` (`file`, `bytes`, `entries`,
 * `client`) once it is whole and checked. A zip is uploaded before the CSV,
 * so a state may hold only these two keys, with no `phase`; the CSV upload
 * keeps the finished zip its form names and deletes any other.
 *
 * One lock per user, `ImportLock( ats_user_<id> )` (option
 * `vakanssi_import_lock_ats_user_<id>`, inside the same uninstall prefix),
 * serialises everything that reads and then writes one user's state or its
 * files: the upload, the check, each import request, the stop and delete
 * actions, the personal-data eraser and the daily clean-up. A step that finds
 * it held is refused rather than queued. Because nothing else can write the
 * state while it is held, a step saves its state without comparing it with
 * the stored one first.
 */
final class AtsState {

	/**
	 * Option name without the `vakanssi_` prefix; the user id is appended.
	 */
	const OPTION_PREFIX = 'import_ats_state_';

	/**
	 * ImportLock key prefix of the per-user lock; the user id is appended.
	 */
	const LOCK_PREFIX = 'ats_user_';

	/**
	 * The full option name for a user.
	 *
	 * @param int $user_id User id.
	 * @return string
	 */
	public static function option_name( $user_id ) {
		return 'vakanssi_' . self::OPTION_PREFIX . (int) $user_id;
	}

	/**
	 * A user's state, or an empty array.
	 *
	 * With `$fresh`, read from the database rather than this request's option
	 * cache: a decision that depends on what another request saved (the
	 * import's cursor and phase, once the lock is held) must not act on the
	 * copy this request read earlier.
	 *
	 * @param int  $user_id User id.
	 * @param bool $fresh   Skip this request's cached copy.
	 * @return array<string, mixed>
	 */
	public static function get( $user_id, $fresh = false ) {
		if ( $fresh ) {
			self::forget_cached_option( self::option_name( $user_id ) );
		}
		$state = vakanssi_option( self::OPTION_PREFIX . (int) $user_id, array() );

		return is_array( $state ) ? $state : array();
	}

	/**
	 * Drop one option from this request's option caches, so the next read
	 * asks the database: its own cache entry, the autoloaded set, and the
	 * list of options known to be missing.
	 *
	 * @param string $name Full option name.
	 * @return void
	 */
	public static function forget_cached_option( $name ) {
		$name = (string) $name;
		wp_cache_delete( $name, 'options' );
		foreach ( array( 'alloptions', 'notoptions' ) as $set ) {
			$cached = wp_cache_get( $set, 'options' );
			if ( is_array( $cached ) && array_key_exists( $name, $cached ) ) {
				unset( $cached[ $name ] );
				wp_cache_set( $set, $cached, 'options' );
			}
		}
	}

	/**
	 * Save a user's state, stamping when it was last touched.
	 *
	 * @param int                  $user_id User id.
	 * @param array<string, mixed> $state   State.
	 * @return bool Whether the stored value is now this state.
	 */
	public static function save( $user_id, array $state ) {
		$state['touched'] = time();
		vakanssi_update_option( self::OPTION_PREFIX . (int) $user_id, $state, false );

		return self::get( $user_id ) === $state;
	}

	/**
	 * The ImportLock key of a user's lock.
	 *
	 * @param int $user_id User id.
	 * @return string
	 */
	public static function lock_key( $user_id ) {
		return self::LOCK_PREFIX . (int) $user_id;
	}

	/**
	 * Take a user's lock. A lock older than {@see ImportLock::STALE_AFTER}
	 * (a crashed request) is taken over.
	 *
	 * @param int $user_id User id.
	 * @return bool Whether this request now holds it.
	 */
	public static function lock( $user_id ) {
		return ImportLock::acquire( self::lock_key( $user_id ) );
	}

	/**
	 * Release a user's lock. Only a request that took it calls this.
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	public static function unlock( $user_id ) {
		ImportLock::release( self::lock_key( $user_id ) );
	}

	/**
	 * Whether any user's lock is held now (stale ones aside), read from the
	 * database: a step of some import is running, and a file of this import
	 * that no state names yet may be one it is writing.
	 *
	 * @return bool
	 */
	public static function any_locked() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the names are per user and unknown in advance; read once per erasure.
		$names = (array) $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( ImportLock::PREFIX . self::LOCK_PREFIX ) . '%'
			)
		);
		foreach ( $names as $name ) {
			self::forget_cached_option( (string) $name );
			if ( '' !== ImportLock::holder( substr( (string) $name, strlen( ImportLock::PREFIX ) ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The user a state option belongs to.
	 *
	 * @param string $option Full option name.
	 * @return int User id, 0 when the name is not a state option.
	 */
	public static function user_of( $option ) {
		$prefix = 'vakanssi_' . self::OPTION_PREFIX;
		$option = (string) $option;
		if ( 0 !== strpos( $option, $prefix ) || ! ctype_digit( substr( $option, strlen( $prefix ) ) ) ) {
			return 0;
		}

		return (int) substr( $option, strlen( $prefix ) );
	}

	/**
	 * The stored file names a state holds: the CSV, its report, the CV zip
	 * and an unfinished zip upload. Only names this import writes count.
	 *
	 * @param array<string, mixed> $state State.
	 * @return string[]
	 */
	public static function named_files( array $state ) {
		$names = array(
			isset( $state['file'] ) ? $state['file'] : '',
			isset( $state['report'] ) ? $state['report'] : '',
			isset( $state['zip']['file'] ) ? $state['zip']['file'] : '',
			isset( $state['zip_part']['file'] ) ? $state['zip_part']['file'] : '',
		);

		return array_values( array_map( 'strval', array_filter( $names, array( AtsStore::class, 'is_ours' ) ) ) );
	}

	/**
	 * Delete a user's state (not the files it names).
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	public static function delete( $user_id ) {
		delete_option( self::option_name( $user_id ) );
	}

	/**
	 * Every stored state on this site, by option name.
	 *
	 * @param bool $fresh Read each from the database, not this request's cache.
	 * @return array<string, array<string, mixed>>
	 */
	public static function all( $fresh = false ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the names are per user and unknown in advance; read once per clean-up.
		$names = (array) $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( 'vakanssi_' . self::OPTION_PREFIX ) . '%'
			)
		);

		$all = array();
		foreach ( $names as $name ) {
			if ( $fresh ) {
				self::forget_cached_option( (string) $name );
			}
			$value = get_option( (string) $name );
			if ( is_array( $value ) ) {
				$all[ (string) $name ] = $value;
			}
		}

		return $all;
	}
}
