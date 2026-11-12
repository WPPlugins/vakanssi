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
	 * The add_option() call is an INSERT, so two requests cannot both create
	 * the row. A lock older than {@see STALE_AFTER} is taken over.
	 *
	 * @param string $source_key Source key.
	 * @param string $holder     One of the HOLDER_* constants.
	 * @return bool Whether the caller now holds the lock.
	 */
	public static function acquire( $source_key, $holder = self::HOLDER_IMPORT ) {
		$name  = self::PREFIX . $source_key;
		$held  = self::parse( get_option( $name, 0 ) );
		$value = self::HOLDER_CLEANUP === $holder ? self::HOLDER_CLEANUP . ':' . time() : time();

		if ( $held['time'] > 0 && time() - $held['time'] < self::STALE_AFTER ) {
			return false;
		}
		if ( $held['time'] > 0 ) {
			// Stale lock from a crashed request: take it over.
			return update_option( $name, $value, false );
		}

		return add_option( $name, $value, '', false );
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
