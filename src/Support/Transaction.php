<?php
/**
 * Nesting-aware database transaction helper.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A tiny transaction wrapper that is safe to use even when an OUTER transaction is
 * already open (e.g. WordPress's test suite wraps each test in one, or a plugin
 * service opened one).
 *
 * Nesting is detected two ways, because `@@autocommit` alone is not a reliable
 * signal: in production (autocommit = 1) a plugin-opened `START TRANSACTION`
 * does NOT flip `@@autocommit` to 0, so a second `Transaction` couldn't tell a
 * real transaction was already open — and issuing its own `START TRANSACTION`
 * would implicitly commit the outer one. So this tracks a process-static depth
 * counter of currently-open REAL (top-level) transactions opened by this class:
 *
 * - If `self::$depth > 0` (this class already has a real transaction open) OR
 *   autocommit is off (e.g. the WP test harness wraps every test in one), it
 *   uses a named `SAVEPOINT` instead of `START TRANSACTION`, so it never
 *   implicitly commits or rolls back the outer transaction.
 * - Otherwise it runs a real `START TRANSACTION` / `COMMIT` / `ROLLBACK` and
 *   maintains the depth counter across the real transaction's lifetime.
 *
 * This keeps services atomic both in production (real nested plugin
 * transactions) and under the test harness (autocommit = 0), without either
 * environment silently downgrading to non-atomic behavior.
 *
 * @internal
 */
final class Transaction {

	/**
	 * Count of currently-open REAL (top-level, non-savepoint) transactions
	 * opened by this class in this process. Incremented after a successful
	 * `START TRANSACTION`, decremented after `COMMIT`/`ROLLBACK`. Used to
	 * detect plugin-opened nesting in production, where `@@autocommit` does
	 * not change for a transaction this class itself started.
	 *
	 * @var int
	 */
	private static $depth = 0;

	/**
	 * WordPress database access object, captured when this transaction opened.
	 *
	 * Deliberately a property here, unlike the repositories, which read the
	 * global per method. A transaction has to be committed or rolled back on the
	 * connection that opened it, so this instance must keep hold of the object
	 * it ran `START TRANSACTION`/`SAVEPOINT` against rather than whatever
	 * `$GLOBALS['wpdb']` happens to be at commit() time. `global $wpdb` in each
	 * method would read the current one and send COMMIT to a connection that
	 * never opened a transaction, leaving the real one open.
	 *
	 * Pinned by TransactionFailClosedTest's two connection-identity tests,
	 * test_a_transaction_closes_on_the_connection_it_opened_not_the_current_global()
	 * and test_a_transaction_rolls_back_on_the_connection_it_opened(). They are the
	 * only tests in the suite that can see the difference: every other assertion
	 * about nesting reads instance flags, so a sweep of this property kept them
	 * all green.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Savepoint name when nested inside an existing transaction; null otherwise.
	 *
	 * @var string|null
	 */
	private $savepoint = null;

	/**
	 * This instance's label, as passed to the constructor. Kept only so it can
	 * be handed to the {@see supported()} test filter.
	 *
	 * @var string
	 */
	private $name;

	/**
	 * Whether a real `START TRANSACTION` or `SAVEPOINT` genuinely succeeded at
	 * construction time — a permanent fact about this instance, never flipped
	 * back to true later. `false` means this Transaction never actually
	 * protected anything: commit()/rollback() become honest no-ops rather than
	 * issuing a real control statement that would lie about connection state.
	 *
	 * @var bool
	 */
	private $protected;

	/**
	 * Whether commit() or rollback() has been called yet (regardless of
	 * whether the closing control statement itself succeeded). Once closed,
	 * {@see is_active()} reports false even if {@see $protected} is true.
	 *
	 * @var bool
	 */
	private $closed = false;

	/**
	 * Protected Transactions open in this process (savepoints included).
	 *
	 * @var int
	 */
	private static $open = 0;

	/**
	 * Callbacks {@see after_commit()} queued, each with the level it was queued at.
	 *
	 * @var array<int, array{0:int, 1:callable}>
	 */
	private static $after_commit = array();

	/**
	 * This instance's level among the open ones; 0 once settled.
	 *
	 * @var int
	 */
	private $level = 0;

	/**
	 * Begin a transaction (or savepoint when already inside one).
	 *
	 * @param string $name A short label used to derive a unique savepoint name.
	 */
	public function __construct( $name = 'tx' ) {
		global $wpdb;
		$this->wpdb = $wpdb;
		$this->name = (string) $name;

		if ( $this->in_transaction() ) {
			$this->savepoint = 'hp_' . preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $name ) ) . '_' . substr( md5( (string) $name . wp_rand() ), 0, 8 );
			$this->protected = self::succeeded( $wpdb->query( $wpdb->prepare( 'SAVEPOINT %i', $this->savepoint ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- transaction control statement; no WordPress API.
		} else {
			$ok              = self::succeeded( $wpdb->query( 'START TRANSACTION' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- transaction control statement; no WordPress API.
			$this->protected = $ok;
			if ( $ok ) {
				++self::$depth;
			}
		}
		if ( $this->protected ) {
			$this->level = ++self::$open;
		}
	}

	/**
	 * Run a callback once the outermost open Transaction commits: at once when
	 * none is open, never when the work it reports is rolled back. For audit
	 * rows and hooks that must not see, or undo, work an outer transaction
	 * can still roll back (an application delete nested in a candidate delete).
	 *
	 * @param callable $callback Callback.
	 * @return void
	 */
	public static function after_commit( callable $callback ) {
		if ( 0 === self::$open ) {
			$callback();
			return;
		}
		self::$after_commit[] = array( self::$open, $callback );
	}

	/**
	 * Close this instance's level: drop what was queued inside it unless it
	 * was kept, hand a kept nested level's queue to its parent (so a later
	 * sibling that rolls back cannot drop committed work's callbacks), and
	 * run the queue when the outermost one commits.
	 *
	 * @param bool $kept Whether its work was committed.
	 * @return void
	 */
	private function settle( $kept ) {
		$level       = $this->level;
		$this->level = 0;
		if ( 0 === $level ) {
			return;
		}
		self::$open = max( 0, self::$open - 1 );
		if ( ! $kept ) {
			self::$after_commit = array_filter(
				self::$after_commit,
				static function ( $entry ) use ( $level ) {
					return $entry[0] < $level;
				}
			);
		} elseif ( self::$open > 0 ) {
			foreach ( self::$after_commit as $i => $entry ) {
				if ( $entry[0] >= $level ) {
					self::$after_commit[ $i ][0] = $level - 1;
				}
			}
		} else {
			$queued             = self::$after_commit;
			self::$after_commit = array();
			foreach ( $queued as $entry ) {
				call_user_func( $entry[1] );
			}
		}
	}

	/**
	 * A Transaction dropped without commit() or rollback() keeps nothing queued.
	 */
	public function __destruct() {
		$this->settle( false );
	}

	/**
	 * Commit the work (or release the savepoint when nested).
	 *
	 * An honest no-op when this Transaction never really opened ({@see $protected}
	 * is false) — issuing a real COMMIT/RELEASE SAVEPOINT for a control
	 * statement that never succeeded would be lying to the server about
	 * connection state.
	 *
	 * A failed RELEASE SAVEPOINT is followed by ROLLBACK TO SAVEPOINT. While the
	 * savepoint still exists (the release failed for another reason), that
	 * takes the work reported as not saved out of the outer transaction. If
	 * the savepoint is already gone, the rollback fails too: when something
	 * else released it, the work stays in the outer transaction and this
	 * class cannot undo it; when something rolled back past it, the work is
	 * already gone.
	 *
	 * @return bool Whether the work is committed: false when COMMIT (or
	 *              RELEASE SAVEPOINT) failed. True when this never opened,
	 *              since the work then committed statement by statement.
	 */
	public function commit() {
		if ( ! $this->protected ) {
			$this->closed = true;
			return true;
		}

		// The connection this transaction opened on, never the global at the
		// time of the call (see the $wpdb property). Named $wpdb so the SQL
		// sniff can read the statement inside the call.
		$wpdb = $this->wpdb;

		if ( null !== $this->savepoint ) {
			$ok = self::succeeded( $wpdb->query( $wpdb->prepare( 'RELEASE SAVEPOINT %i', $this->savepoint ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- transaction control statement; no WordPress API.
			if ( ! $ok ) {
				// The caller is told the save failed, so take its writes out of
				// the outer transaction, which someone else will commit. Only
				// possible while the savepoint exists (see above).
				$wpdb->query( $wpdb->prepare( 'ROLLBACK TO SAVEPOINT %i', $this->savepoint ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- transaction control statement; no WordPress API.
			}
		} else {
			$ok          = self::succeeded( $wpdb->query( 'COMMIT' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- transaction control statement; no WordPress API.
			self::$depth = max( 0, self::$depth - 1 );
		}
		$this->closed = true;
		$this->settle( $ok );

		return $ok;
	}

	/**
	 * Roll back the work (or to the savepoint when nested).
	 *
	 * An honest no-op when this Transaction never really opened — see
	 * {@see commit()}. A caller doing safety-critical work must check
	 * {@see supported()} to know whether this rollback is real BEFORE relying
	 * on it, since a false `protected` means no data was actually protected in
	 * the first place, rollback or not.
	 *
	 * @return void
	 */
	public function rollback() {
		if ( ! $this->protected ) {
			$this->closed = true;
			return;
		}

		// The connection this transaction opened on; see commit().
		$wpdb = $this->wpdb;

		if ( null !== $this->savepoint ) {
			$wpdb->query( $wpdb->prepare( 'ROLLBACK TO SAVEPOINT %i', $this->savepoint ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- transaction control statement; no WordPress API.
		} else {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- transaction control statement; no WordPress API.
			self::$depth = max( 0, self::$depth - 1 );
		}
		$this->closed = true;
		$this->settle( false );
	}

	/**
	 * Whether this Transaction is CURRENTLY providing real protection: a
	 * genuine `START TRANSACTION`/`SAVEPOINT` succeeded and neither commit()
	 * nor rollback() has run yet. Goes false once closed, REGARDLESS of
	 * {@see supported()} — a caller mid-flight checks this to know whether it
	 * can still rely on the transaction being open.
	 *
	 * @return bool
	 */
	public function is_active() {
		return $this->protected && ! $this->closed;
	}

	/**
	 * Whether this Transaction instance was ever genuinely backed by a real
	 * `START TRANSACTION` or `SAVEPOINT` — a permanent fact fixed at
	 * construction time, unaffected by a later commit()/rollback(). Callers
	 * doing safety-critical reporting AFTER the transaction has already been
	 * closed (e.g. choosing "rolled back" vs "partially completed" copy) must
	 * use this, not {@see is_active()} (which is deliberately false once
	 * closed either way).
	 *
	 * `false` here means the guarded operation was never actually atomic —
	 * either the control statement failed outright, or (via the test-only
	 * filter below) the engine is known not to support real rollback.
	 *
	 * @return bool
	 */
	public function supported() {
		/**
		 * Filters whether this Transaction instance is reported as genuinely
		 * transaction-backed. Internal/test-only: lets a test simulate a
		 * non-transactional engine (e.g. MyISAM) giving no real rollback,
		 * without needing to actually create one, so callers that brand their
		 * failure messaging on this signal (e.g. DataReset) can be tested
		 * deterministically.
		 *
		 * @param bool   $protected Whether a real START TRANSACTION/SAVEPOINT succeeded.
		 * @param string $name      This Transaction's constructor label.
		 */
		return (bool) apply_filters( 'vakanssi/transaction/supported', $this->protected, $this->name );
	}

	/**
	 * Whether a transaction is already active — either a real one this class
	 * opened (tracked via the depth counter, the only reliable signal in
	 * production where a plugin-opened `START TRANSACTION` doesn't flip
	 * autocommit), or the ambient session already has autocommit off (the
	 * WP test harness wraps every test in a transaction this class never
	 * opened, so the depth counter can't see it).
	 *
	 * @return bool
	 */
	private function in_transaction() {
		if ( self::$depth > 0 ) {
			return true;
		}
		// The SQLite integration (WordPress Playground) answers
		// `SELECT @@autocommit` with NULL, inside a transaction or not, and
		// (int) NULL is 0: every transaction looked nested, so it issued a
		// SAVEPOINT. That driver follows MySQL's autocommit rule and silently
		// discards a SAVEPOINT outside a transaction, so nothing was protected
		// and the RELEASE that followed failed with "SAVEPOINT ... does not
		// exist", printed into the response. Ask the driver instead.
		if ( \Vakanssi\Database\Schema::is_sqlite( $this->wpdb ) ) {
			return $this->in_transaction_on_sqlite();
		}
		// autocommit = 0 means a transaction is implicitly/explicitly open.
		return 0 === (int) $this->wpdb->get_var( 'SELECT @@autocommit' );
	}

	/**
	 * Whether the SQLite integration's driver has a transaction open.
	 *
	 * Its WP_MySQL_On_SQLite driver tracks this itself (inTransaction(), the PDO
	 * API it emulates). Measured on Playground (driver 3.0.2): START TRANSACTION,
	 * nested SAVEPOINT / ROLLBACK TO / RELEASE, COMMIT and ROLLBACK all behave
	 * as on MySQL inside a real transaction, so once this answers correctly the
	 * class gets real atomicity there too. An older driver without the method
	 * reads as "not in a transaction", which opens a real one.
	 *
	 * @return bool
	 */
	private function in_transaction_on_sqlite() {
		if ( ! method_exists( $this->wpdb, 'get_driver' ) ) {
			return false;
		}
		try {
			$driver = $this->wpdb->get_driver();
		} catch ( \Throwable $e ) {
			return false;
		}

		return is_object( $driver ) && method_exists( $driver, 'inTransaction' ) && (bool) $driver->inTransaction();
	}

	/**
	 * Reset the real-transaction depth counter. Test isolation only — never
	 * call this from plugin code. Without it, a test that leaves a real
	 * transaction "open" (e.g. asserts mid-flow without committing/rolling
	 * back) would leak `self::$depth` into the next test.
	 *
	 * @internal Test-only.
	 * @return void
	 */
	public static function reset_depth_for_tests() {
		self::$depth        = 0;
		self::$open         = 0;
		self::$after_commit = array();
	}

	/**
	 * Whether a transaction-control statement succeeded, from its
	 * `$wpdb->query()` result. That returns `false` specifically on a database
	 * error (the same contract DataReset::reset() already relies on for its
	 * own DELETE statements); anything else means the statement went through.
	 *
	 * Takes the RESULT rather than the SQL, so each statement is written, and
	 * prepared, where it runs.
	 *
	 * @param int|bool $result `$wpdb->query()` return value.
	 * @return bool
	 */
	private static function succeeded( $result ) {
		return false !== $result;
	}
}
