<?php
/**
 * Per-source import log.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Human-readable import log, persisted per source in a capped array option
 * (`vakanssi_import_log_{source_key}`).
 *
 * Lines added during a run are buffered in memory and written once by
 * {@see flush()}, so a 25-item batch does not issue 25 option writes. The
 * stored log keeps the newest {@see MAX_LINES} lines; older lines drop off.
 */
class ImportLog {

	/**
	 * Maximum stored log lines per source (oldest dropped first).
	 */
	const MAX_LINES = 500;

	/**
	 * Source key this log belongs to.
	 *
	 * @var string
	 */
	private $source_key;

	/**
	 * Lines added (and not yet flushed) during this request.
	 *
	 * @var string[]
	 */
	private $added = array();

	/**
	 * Rows this run's {@see \Vakanssi\Modules\Import\ImportRunner} skipped
	 * because the `vakanssi/import/row` filter vetoed them, keyed by row type
	 * (`jobs`/`applications`) — see {@see mark_skipped()}.
	 *
	 * @var array<string, int>
	 */
	private $skipped = array();

	/**
	 * Constructor.
	 *
	 * @param string $source_key Source key (e.g. `wpjo`).
	 */
	public function __construct( $source_key ) {
		$this->source_key = (string) $source_key;
	}

	/**
	 * Buffer a log line for this run.
	 *
	 * @param string $line Human-readable line.
	 * @return void
	 */
	public function add( $line ) {
		$this->added[] = (string) $line;
	}

	/**
	 * Lines added during this run (for the batch-progress response).
	 *
	 * @return string[]
	 */
	public function added() {
		return $this->added;
	}

	/**
	 * Record a row skipped by the `vakanssi/import/row` filter, so
	 * {@see \Vakanssi\Modules\Import\ImportRunner::run_batch()} can fold the
	 * count into the run's skipped tally.
	 *
	 * @since 0.32.0
	 *
	 * @param string $type Row type (`jobs` or `applications`).
	 * @return void
	 */
	public function mark_skipped( $type ) {
		$type                   = (string) $type;
		$this->skipped[ $type ] = ( $this->skipped[ $type ] ?? 0 ) + 1;
	}

	/**
	 * Rows skipped this call for a given type via {@see mark_skipped()}.
	 *
	 * @since 0.32.0
	 *
	 * @param string $type Row type (`jobs` or `applications`).
	 * @return int
	 */
	public function skipped( $type ) {
		return (int) ( $this->skipped[ (string) $type ] ?? 0 );
	}

	/**
	 * Persist the buffered lines to the capped option.
	 *
	 * @return void
	 */
	public function flush() {
		if ( array() === $this->added ) {
			return;
		}

		$lines = array_merge( self::read( $this->source_key ), $this->added );
		if ( count( $lines ) > self::MAX_LINES ) {
			$lines = array_slice( $lines, -self::MAX_LINES );
		}

		vakanssi_update_option( 'import_log_' . $this->source_key, $lines );
	}

	/**
	 * The stored log lines for a source, oldest first.
	 *
	 * @param string $source_key Source key.
	 * @return string[]
	 */
	public static function read( $source_key ) {
		$lines = vakanssi_option( 'import_log_' . (string) $source_key, array() );

		return is_array( $lines ) ? array_values( array_map( 'strval', $lines ) ) : array();
	}

	/**
	 * The newest stored log lines for a source, oldest first.
	 *
	 * @param string $source_key Source key.
	 * @param int    $count      Maximum lines to return.
	 * @return string[]
	 */
	public static function tail( $source_key, $count = 50 ) {
		return array_slice( self::read( $source_key ), -max( 1, (int) $count ) );
	}
}
