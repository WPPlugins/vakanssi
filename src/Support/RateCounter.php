<?php
/**
 * Concurrency-safe windowed counters.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A fixed-window counter that is correct under concurrent requests.
 *
 * The public apply form's throttles are the plugin's only anti-abuse boundary on
 * an unauthenticated write path, so they have to hold during a flood — which is
 * precisely when a `get_transient()` → `set_transient()` read-modify-write
 * fails: every parallel request reads the same value and writes back the same
 * `n + 1`, so a 30-request burst can leave the counter at 2. The limiter then
 * only works against a sequential attacker, i.e. against nobody.
 *
 * Every mutation here is therefore ONE `INSERT … ON DUPLICATE KEY UPDATE`
 * statement against `wp_options` (whose `option_name` index is UNIQUE), the same
 * atomic-upsert primitive {@see \Vakanssi\Database\Repositories\ApplicationMetaRepository::set()}
 * already relies on. Increment and window-reset are
 * decided inside the statement, so no reader can observe or clobber a partial
 * update. There is no lock and no extra round trip on the success path: one
 * statement per counted event.
 *
 * ## Why the database and not the object cache
 *
 * `wp_cache_incr()` is atomic only when a real persistent object cache is
 * installed. WordPress's default cache is a per-request PHP array, so on a stock
 * install every concurrent request would start from 0 and the limiter would be
 * strictly worse than the transient version it replaces. A correctness control
 * cannot be conditional on optional infrastructure, so this always goes to the
 * database — and deliberately reads with `$wpdb` rather than `get_option()`, so
 * a cached (per-request or shared) view can never answer the question "how many
 * requests have there been". Cost is one indexed row lookup per check, no worse
 * than the transient it replaces (which cost up to two).
 *
 * Values are stored as `<window-expiry-unix>:<count>`. Rows are non-autoloaded
 * and swept opportunistically by {@see purge_expired()}, so an expired window
 * both reads as zero and eventually disappears.
 */
final class RateCounter {

	/**
	 * Option-name prefix for stored counters. Also swept by `uninstall.php`.
	 */
	const PREFIX = 'vakanssi_rc_';

	/**
	 * Rows removed per opportunistic garbage-collection pass.
	 */
	const GC_LIMIT = 500;

	/**
	 * Odds (1 in N) that a write also sweeps expired rows.
	 */
	const GC_ODDS = 50;

	/**
	 * Count one event against a key, atomically.
	 *
	 * Starts a fresh window when none is live, otherwise increments the current
	 * one and leaves its expiry untouched (fixed window, matching the previous
	 * transient TTL semantics).
	 *
	 * Returns the count AFTER this event, so a caller can enforce a limit on the
	 * value it just produced rather than on a value it read earlier — the
	 * check-then-act gap being the other half of the same race. The statement
	 * hands the new count back through `LAST_INSERT_ID()`, so this still costs
	 * exactly one round trip.
	 *
	 * @param string $key    Logical counter key.
	 * @param int    $window Window length in seconds.
	 * @return int Count after this event.
	 */
	public static function increment( $key, $window ) {
		global $wpdb;

		$now     = time();
		$expires = $now + max( 1, (int) $window );

		// The SQLite integration (WordPress Playground) has neither
		// SUBSTRING_INDEX() nor LAST_INSERT_ID(expr), so the statement below is
		// a printed database error there and nothing is counted.
		if ( \Vakanssi\Database\Schema::is_sqlite() ) {
			$count = self::increment_on_sqlite( self::option_name( $key ), $now, $expires );
			if ( 1 === wp_rand( 1, self::GC_ODDS ) ) {
				self::purge_expired();
			}
			return $count;
		}

		// The single atomic upsert that counts one event.
		//
		// The CASE runs inside the UPDATE, so the "is the window still live?"
		// decision and the increment happen in one statement under the row
		// lock: a concurrent request can neither read a half-applied value nor
		// overwrite one. A malformed value (or one written by something else)
		// casts to 0, reads as expired, and is reset, failing to a fresh window
		// rather than to a corrupt count.
		//
		// `LAST_INSERT_ID(expr)` is a session-local side channel: it sets (and
		// returns) the value the client then reads as the insert id, which is
		// how this learns the post-increment count without a second query.
		//
		// RateCounterConcurrencyTest captures this exact statement through the
		// `query` filter and replays it from parallel processes on their own
		// connections, proving atomicity against a real database, and
		// SqliteSupportBranchesTest pins its text byte for byte (which is why
		// the continuation lines keep the indentation they had when it was
		// written one level shallower).
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomic counter row in wp_options; get_option()/update_option() cannot increment atomically.
			$wpdb->prepare(
				"INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')
			ON DUPLICATE KEY UPDATE option_value = CASE
				WHEN CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) <= %d
					THEN CONCAT(%d, ':', LAST_INSERT_ID(1))
				ELSE CONCAT(
					SUBSTRING_INDEX(option_value, ':', 1),
					':',
					LAST_INSERT_ID( CAST(SUBSTRING_INDEX(option_value, ':', -1) AS UNSIGNED) + 1 )
				)
			END",
				array( $wpdb->options, self::option_name( $key ), (int) $expires . ':1', (int) $now, (int) $expires )
			)
		);

		// MySQL reports 1 affected row for a plain INSERT (a brand-new window,
		// so the count is 1 by definition) and 2 for the ON DUPLICATE KEY
		// UPDATE branch, where the statement stashed the new count in
		// LAST_INSERT_ID(). Anything else is unexpected — read it back rather
		// than guess.
		$affected = (int) $wpdb->rows_affected;
		if ( 1 === $affected ) {
			$count = 1;
		} elseif ( 2 === $affected ) {
			$count = (int) $wpdb->insert_id;
		} else {
			$count = self::get( $key );
		}

		// Opportunistic GC: these rows have no `_transient_timeout_` twin for
		// core's transient cleaner to find, so they clean up after themselves
		// rather than needing another scheduled event.
		if ( 1 === wp_rand( 1, self::GC_ODDS ) ) {
			self::purge_expired();
		}

		return max( 1, $count );
	}

	/**
	 * The current count for a key, or 0 when the window has expired.
	 *
	 * Read straight from the database on purpose — see the class docblock.
	 *
	 * @param string $key Logical counter key.
	 * @return int
	 */
	public static function get( $key ) {
		global $wpdb;

		$value = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reads a rate-limit counter row (vakanssi_rc_*) in wp_options with $wpdb on purpose: get_option() may answer from a cache, and the count must be the stored value (see the class docblock).
			$wpdb->prepare(
				'SELECT option_value FROM %i WHERE option_name = %s',
				array( $wpdb->options, self::option_name( $key ) )
			)
		);

		if ( ! is_string( $value ) ) {
			return 0;
		}

		$split = strpos( $value, ':' );
		if ( false === $split ) {
			return 0;
		}

		$expires = (int) substr( $value, 0, $split );
		if ( $expires <= time() ) {
			return 0;
		}

		return (int) substr( $value, $split + 1 );
	}

	/**
	 * The stored option name for a logical key.
	 *
	 * @param string $key Logical counter key.
	 * @return string
	 */
	public static function option_name( $key ) {
		return self::PREFIX . md5( (string) $key );
	}

	/**
	 * The SQLite-only increment: read, decide, write, inside one transaction.
	 *
	 * Follows the MySQL statement in {@see increment()}: the expiry is the text before the first
	 * `:` and the count the text after the last one, each read roughly the way
	 * MySQL's CAST( ... AS UNSIGNED ) reads it (spaces/tabs, an optional `+`,
	 * then leading digits, else 0). An expiry at or before now starts a fresh
	 * window `<expires>:1`; otherwise the stored expiry text is kept and the
	 * count goes up by one. Returns the count it wrote.
	 *
	 * It matches MySQL for every value this class writes (`<int>:<int>`,
	 * non-negative) and for the malformed shapes in
	 * SqliteSupportBranchesTest's parity test, run against MySQL 8.0.44:
	 * `<future>:abc`, no colon, leading spaces, two colons, digits then junk,
	 * garbage, and a leading `+`, tab or newline (like MySQL it skips only
	 * spaces and tabs; MariaDB skips a leading newline too, measured on
	 * 10.11.19, so there a hand-edited `\n<expiry>:<n>` row keeps its window
	 * where this starts a fresh one). It does NOT match MySQL on these, measured by review
	 * against 8.0.44; none can come from this class:
	 *
	 * - a negative count (`<future>:-3`): MySQL wraps it to an unsigned value
	 *   and writes 18446744073709551614; this writes 1;
	 * - a negative expiry (`-5:3`): MySQL wraps it and treats the window as
	 *   live; this treats it as 0, expired;
	 * - a count at or above PHP_INT_MAX: PHP clamps the read to PHP_INT_MAX
	 *   and the increment becomes a float.
	 *
	 * An expiry too large for UNSIGNED (`99999999999999999999999:…`) errors
	 * only under a strict SQL mode, which wpdb removes from its session
	 * (STRICT_TRANS_TABLES is in wpdb::$incompatible_modes); under the mode
	 * wpdb actually runs, MySQL clamps it and counts, as this does.
	 *
	 * Atomic for the reason the MySQL statement is, by a different mechanism.
	 * SQLite allows one writer per database file at a time, and the
	 * integration opens every transaction with BEGIN IMMEDIATE, which takes
	 * that write lock before the read. So no other request can write the row
	 * between this read and this write: a concurrent increment waits, then
	 * reads the value written here. Nested inside an outer Transaction (a
	 * SAVEPOINT), the outer BEGIN IMMEDIATE already holds the lock. If no
	 * transaction could be opened at all it still counts, just without that
	 * guarantee; production SQLite is not a supported target.
	 *
	 * @param string $option_name Stored option name.
	 * @param int    $now         Current unix time.
	 * @param int    $expires     Unix time a fresh window ends.
	 * @return int Count after this event.
	 */
	private static function increment_on_sqlite( $option_name, $now, $expires ) {
		global $wpdb;

		$tx = new Transaction( 'rate_counter' );

		$value = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reads the counter row inside the transaction that the INSERT below completes; get_option() may answer from a cache, and the count must be the stored value.
			$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', array( $wpdb->options, (string) $option_name ) )
		);

		$fresh = (int) $expires . ':1';
		$count = 1;
		$next  = $fresh;
		if ( is_string( $value ) ) {
			// The text before the first colon and after the last one, as MySQL's SUBSTRING_INDEX with 1 and -1 splits it.
			$colon = strpos( $value, ':' );
			$head  = false === $colon ? $value : substr( $value, 0, $colon );
			$last  = strrpos( $value, ':' );
			$tail  = false === $last ? $value : substr( $value, $last + 1 );

			if ( self::cast_unsigned( $head ) > (int) $now ) {
				$count = self::cast_unsigned( $tail ) + 1;
				$next  = $head . ':' . $count;
			}
		}

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomic counter row in wp_options; get_option()/update_option() cannot increment atomically.
			$wpdb->prepare(
				"INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = %s",
				array( $wpdb->options, (string) $option_name, $fresh, $next )
			)
		);

		$tx->commit();

		return $count;
	}

	/**
	 * A string read the way MySQL's CAST( ... AS UNSIGNED ) reads an ordinary
	 * non-negative value: leading spaces and tabs skipped, an optional `+`,
	 * then leading digits, else 0. Not a full emulation: see the differences
	 * listed at {@see increment_on_sqlite()}.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	private static function cast_unsigned( $text ) {
		return 1 === preg_match( '/^[ \t]*\+?(\d+)/', (string) $text, $digits ) ? (int) $digits[1] : 0;
	}

	/**
	 * Delete a bounded batch of expired counters.
	 *
	 * @return void
	 */
	public static function purge_expired() {
		global $wpdb;

		// Same statement with SUBSTR()/INSTR() for the SQLite integration,
		// which has no SUBSTRING_INDEX(). Measured working there.
		if ( \Vakanssi\Database\Schema::is_sqlite() ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- bounded DELETE (GC_LIMIT rows) of expired vakanssi_rc_* counter rows in wp_options; no WordPress API deletes options by name pattern.
				$wpdb->prepare(
					"DELETE FROM %i
					WHERE option_name LIKE %s
						AND CAST(SUBSTR(option_value, 1, INSTR(option_value, ':') - 1) AS UNSIGNED) <= %d
					LIMIT %d",
					array( $wpdb->options, $wpdb->esc_like( self::PREFIX ) . '%', time(), self::GC_LIMIT )
				)
			);
			return;
		}

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- bounded DELETE (GC_LIMIT rows) of expired vakanssi_rc_* counter rows in wp_options; no WordPress API deletes options by name pattern.
			$wpdb->prepare(
				"DELETE FROM %i
				WHERE option_name LIKE %s
					AND CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) <= %d
				LIMIT %d",
				array( $wpdb->options, $wpdb->esc_like( self::PREFIX ) . '%', time(), self::GC_LIMIT )
			)
		);
	}
}
