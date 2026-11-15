<?php
/**
 * The per-source lock shared by the import and the old-file cleanup.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One lock per import source, held while an import batch or a cleanup batch
 * runs, so the two can never run at the same time. A re-run of a finished
 * import resets its state ({@see ImportRunner::run_batch()}), and the cleanup
 * relies on that state saying "done".
 *
 * The option holds the time it was taken. An import keeps the plain integer it
 * always stored; a cleanup stores `cleanup:<time>`, so a refused import can say
 * which of the two is running.
 */
final class ImportLock {

	/**
	 * Option name prefix; the source key is appended.
	 */
	const PREFIX = 'vakanssi_import_lock_';

	/**
	 * Age after which a lock left by a crashed request may be taken over.
	 */
	const STALE_AFTER = 5 * MINUTE_IN_SECONDS;

	/**
	 * Who holds the lock.
	 */
	const HOLDER_IMPORT  = 'import';
	const HOLDER_CLEANUP = 'cleanup';

	/**
	 * Take the lock for a source.
	 *
	 * The read below only answers the common case. The write is the real
	 * check: a fresh lock is an `INSERT IGNORE`, which creates the row only if
	 * it does not exist yet (core's add_option() is
	 * `INSERT ... ON DUPLICATE KEY UPDATE`, so a second caller overwrote the
	 * holder and was told it held the lock too), and a takeover of a lock
	 * older than {@see STALE_AFTER} only replaces the exact value read. One
	 * affected row means this caller won.
	 *
	 * @param string $source_key Source key.
	 * @param string $holder     One of the HOLDER_* constants.
	 * @return bool Whether the caller now holds the lock.
	 */
	public static function acquire( $source_key, $holder = self::HOLDER_IMPORT ) {
		global $wpdb;

		$name  = self::PREFIX . $source_key;
		$raw   = get_option( $name, 0 );
		$held  = self::parse( $raw );
		$value = self::HOLDER_CLEANUP === $holder ? self::HOLDER_CLEANUP . ':' . time() : (string) time();

		if ( $held['time'] > 0 && time() - $held['time'] < self::STALE_AFTER ) {
			return false;
		}
		if ( $held['time'] > 0 ) {
			// Stale lock from a crashed request: take it over, unless someone else just did.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $value, $name, (string) $raw ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- compare-and-swap on this plugin's own lock row; update_option() cannot make the write conditional on the value read.
		} else {
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $wpdb->options, $name, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- insert-if-absent of this plugin's own lock row; add_option() overwrites an existing row.
		}
		$won = 1 === (int) $wpdb->rows_affected;

		// The row changed behind the option cache either way.
		wp_cache_delete( $name, 'options' );
		$missing = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $missing ) && isset( $missing[ $name ] ) ) {
			unset( $missing[ $name ] );
			wp_cache_set( 'notoptions', $missing, 'options' );
		}

		return $won;
	}

	/**
	 * Release the lock for a source.
	 *
	 * @param string $source_key Source key.
	 * @return void
	 */
	public static function release( $source_key ) {
		delete_option( self::PREFIX . $source_key );
	}

	/**
	 * Who holds a live (not stale) lock for a source, or '' when nobody does.
	 *
	 * @param string $source_key Source key.
	 * @return string
	 */
	public static function holder( $source_key ) {
		$held = self::parse( get_option( self::PREFIX . $source_key, 0 ) );
		if ( $held['time'] <= 0 || time() - $held['time'] >= self::STALE_AFTER ) {
			return '';
		}

		return $held['holder'];
	}

	/**
	 * Read a stored lock value.
	 *
	 * @param mixed $value Stored option value.
	 * @return array{holder: string, time: int}
	 */
	private static function parse( $value ) {
		$value  = is_scalar( $value ) ? (string) $value : '';
		$prefix = self::HOLDER_CLEANUP . ':';
		if ( 0 === strpos( $value, $prefix ) ) {
			return array(
				'holder' => self::HOLDER_CLEANUP,
				'time'   => (int) substr( $value, strlen( $prefix ) ),
			);
		}

		return array(
			'holder' => self::HOLDER_IMPORT,
			'time'   => (int) $value,
		);
	}
}
