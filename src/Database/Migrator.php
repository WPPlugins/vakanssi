<?php
/**
 * Schema migrator.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates and upgrades the plugin's custom tables via {@see dbDelta()}.
 *
 * `dbDelta()` is idempotent — it creates missing tables and reconciles columns —
 * so running the migration repeatedly is safe. A stored schema-version option
 * lets the upgrade path skip work when nothing has changed.
 */
class Migrator {

	/**
	 * Option key tracking the installed schema version.
	 */
	const OPTION = 'schema_version';

	/**
	 * Option key recording which tables the last completed migration created.
	 *
	 * The schema version alone cannot tell two copies of the plugin apart when
	 * they share a version but create different sets of tables: replacing one
	 * with the other leaves {@see self::OPTION} matching, so the tables the
	 * second copy needs would never be created. Comparing this signature as well
	 * re-runs the migration once whenever the set changes, in either direction.
	 */
	const TABLES_OPTION = 'schema_tables';

	/**
	 * Columns added after their table existed that writers depend on, by
	 * logical table name. migrate() persists the version only when each exists.
	 */
	const REQUIRED_COLUMNS = array(
		'applications' => array( 'stage_version' ),
	);

	/**
	 * The table set this copy of the plugin creates, as a stable string.
	 *
	 * @return string Sorted, comma-separated logical table names.
	 */
	public static function table_set_signature() {
		$names = Schema::table_names();
		sort( $names );

		return implode( ',', $names );
	}

	/**
	 * Run the migration if the installed schema version is out of date, or the
	 * set of tables this copy creates differs from the one last migrated for.
	 *
	 * The return value is what {@see \Vakanssi\Core\Plugin::maybe_upgrade()}
	 * gates the `vakanssi/upgraded` hook on: upgrade callbacks run against the
	 * new schema, so firing them after an incomplete migration would run repairs
	 * against tables or indexes that are not there yet.
	 *
	 * @param bool $force Run even when the version matches (used on activation).
	 * @return bool True when the schema is at {@see Schema::VERSION} afterwards
	 *              (including the already-current early return); false when the
	 *              migration bailed incomplete and will be retried.
	 */
	public function migrate( $force = false ) {
		$installed = vakanssi_option( self::OPTION );
		$tables    = self::table_set_signature();

		if ( ! $force && Schema::VERSION === $installed && vakanssi_option( self::TABLES_OPTION ) === $tables ) {
			return true;
		}

		// dbDelta() is defined in wp-admin/includes/upgrade.php, which WordPress
		// does not load on activation, front-end or REST requests, so it is
		// loaded here before any dbDelta() call.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// dbDelta creates/extends tables but never drops indexes; run targeted
		// pre-migration cleanup for known version transitions first.
		$this->pre_migrate( $installed );

		foreach ( $this->table_definitions() as $sql ) {
			dbDelta( $sql );
		}

		// Tables just came into (or out of) existence; drop any cached answers so
		// the InnoDB conversion, the version-persist checks, and any GDPR code that
		// runs later this request see the real, post-dbDelta state.
		Schema::flush_table_exists_cache();

		// dbDelta() creates a NEW table with whatever ENGINE= its CREATE TABLE
		// statement declares, but it never rewrites an EXISTING table's engine
		// — it only diffs columns and indexes. A table left on MyISAM (a
		// MyISAM-default host, or one created before Schema::definitions()
		// declared ENGINE=InnoDB) needs this explicit step, or every
		// Support\Transaction built on top of it stays a silent no-op.
		$this->convert_tables_to_innodb();

		// dbDelta() can silently fail to create/repair a table, or to add an
		// index (DB permissions, storage limits, …), and convert_tables_to_innodb()
		// can silently fail a single ALTER the same way. Only persist the new
		// version — and only fire the migrated hook — when every expected
		// table genuinely exists AND the UNIQUE indexes that close duplicate-
		// row races are genuinely in place AND the InnoDB conversion is not
		// stuck in a retryable state; otherwise leave the old version in place so
		// the next maybe_upgrade() retries instead of believing the site is
		// already up to date. Column-level verification beyond these specific
		// indexes is intentionally out of scope.
		//
		// The InnoDB clause is deliberately asymmetric: a table that isn't
		// InnoDB only blocks the version when InnoDB IS available (a genuinely
		// failed/incomplete conversion, worth retrying). On a truly
		// InnoDB-incapable host (MyISAM-only), the conversion can never
		// succeed, so holding the version back there would retry a no-hope
		// migration on every admin_init forever — worse than the current
		// best-effort behaviour. See innodb_available().
		if ( ! $this->all_tables_exist() || ! $this->unique_indexes_exist() || ! $this->required_columns_exist() || ( ! $this->all_tables_innodb() && $this->innodb_available() ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- deliberate fault-isolation logging; no dedicated logger exists for boot-time failures.
			error_log( sprintf( 'vakanssi: schema migration to v%s incomplete: not all tables/indexes/required columns exist, or an InnoDB-capable host has not finished converting every table; version left at %s so the next maybe_upgrade() retries.', Schema::VERSION, false === $installed ? '(none)' : (string) $installed ) );
			return false;
		}

		vakanssi_update_option( self::OPTION, Schema::VERSION );
		// Autoloaded: migrate() reads it on every request.
		vakanssi_update_option( self::TABLES_OPTION, $tables, true );

		/**
		 * Fires after the schema has been created or upgraded.
		 *
		 * @param string $version The schema version now installed.
		 */
		do_action( 'vakanssi/schema/migrated', Schema::VERSION );

		return true;
	}

	/**
	 * The CREATE TABLE definitions to run through dbDelta().
	 *
	 * Isolated into its own method (rather than calling Schema::definitions()
	 * directly in migrate()) so tests can simulate a partial/failed migration —
	 * e.g. dbDelta silently failing on one table under DB permission or storage
	 * limits — without needing to actually break dbDelta itself.
	 *
	 * @return array<string, string>
	 */
	protected function table_definitions() {
		return Schema::definitions();
	}

	/**
	 * Targeted, idempotent cleanup that must run before dbDelta on upgrades.
	 *
	 * Skipped on a fresh install (no prior version). dbDelta cannot drop or
	 * re-type an existing index, so legacy keys that changed shape between
	 * versions are dropped here and re-created by dbDelta with the new shape.
	 *
	 * @param string|false $installed Previously-installed schema version.
	 * @return void
	 */
	private function pre_migrate( $installed ) {
		// Fresh install: tables do not exist yet, nothing to clean up.
		if ( false === $installed || '' === (string) $installed ) {
			return;
		}

		// v1 -> v2: candidates moved its UNIQUE key from `email` to
		// `email_normalized`.
		if ( (int) $installed < 2 ) {
			$this->drop_index_if_exists( 'candidates', 'email' );
		}

		// v10 -> v11: application_meta gains a UNIQUE key that closes a
		// duplicate-row race (delete-then-insert in ApplicationMetaRepository::set()).
		// MySQL refuses to add a UNIQUE index while duplicate values exist, so
		// any pre-existing duplicates are collapsed (keeping the highest id —
		// the most recent write) before dbDelta runs, and the old, now-
		// redundant index shape is dropped so dbDelta can add the new UNIQUE
		// index under a fresh name.
		if ( (int) $installed < 11 ) {
			$this->collapse_duplicates( 'application_meta', 'application_id', 'meta_key' );
			$this->drop_index_if_exists( 'application_meta', 'application_key' );
		}

	}

	/**
	 * Convert any plugin table not already on InnoDB to InnoDB in place (an
	 * `ALTER TABLE ... ENGINE=InnoDB` preserves every row — this is a storage
	 * conversion, not a rebuild-from-scratch).
	 *
	 * Idempotent: each table's actual engine is read from
	 * `information_schema.TABLES` first (one batched query for every plugin
	 * table) and only a genuinely non-InnoDB table is ALTERed, so re-running
	 * this on an already-converted install is a cheap read with no ALTERs.
	 * Non-fatal: a very old or restricted host may not offer the InnoDB
	 * engine at all, or a single ALTER may fail (permissions, storage limits)
	 * — either is logged rather than blocking the rest of migrate(). A failed
	 * ALTER on an InnoDB-capable host is instead caught by the version-persist
	 * gate below, via {@see all_tables_innodb()}.
	 *
	 * Protected (not private), like {@see table_definitions()}, purely so
	 * integration tests can stand in a no-op subclass for "the conversion
	 * attempted and failed" without needing to force a real ALTER to fail.
	 *
	 * @return void
	 */
	protected function convert_tables_to_innodb() {
		global $wpdb;

		// SQLite has no storage engines to convert between, and it is
		// transactional already. Its MySQL emulation answers information_schema
		// TABLES with ENGINE=InnoDB but has no information_schema.ENGINES at all,
		// so asking innodb_available() there prints a database error on
		// activation (measured on WordPress Playground).
		if ( Schema::is_sqlite() ) {
			return;
		}

		if ( ! $this->innodb_available() ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- deliberate fault-isolation logging; no dedicated logger exists for boot-time failures.
			error_log( 'vakanssi: the InnoDB storage engine is not available on this server; plugin tables could not be converted for transactional safety.' );
			return;
		}

		$tables = array();
		foreach ( self::table_names() as $name ) {
			$tables[] = vakanssi_table( $name );
		}
		if ( array() === $tables ) {
			return;
		}

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema introspection (information_schema.TABLES) of the plugin's own tables during migration; no WordPress API reports a table's storage engine.
			$wpdb->prepare(
				'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME IN (' . implode( ', ', array_fill( 0, count( $tables ), '%s' ) ) . ')',
				array_merge( array( DB_NAME ), $tables )
			)
		);

		foreach ( (array) $rows as $row ) {
			$engine = isset( $row->ENGINE ) ? (string) $row->ENGINE : ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- information_schema's own column name.
			if ( '' === $engine || 0 === strcasecmp( $engine, 'InnoDB' ) ) {
				continue;
			}

			// Table name comes back from information_schema against our own
			// known table list, not user input.
			$table = (string) $row->TABLE_NAME; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- information_schema's own column name.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ENGINE=InnoDB', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema migration: converts one of the plugin's own tables to InnoDB; no WordPress API changes a table's storage engine.
			if ( '' !== $wpdb->last_error ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- deliberate fault-isolation logging; no dedicated logger exists for boot-time failures.
				error_log( sprintf( 'vakanssi: failed to convert table %s to InnoDB: %s', $table, $wpdb->last_error ) );
			}
		}
	}

	/**
	 * Whether the server offers the InnoDB storage engine at all. Cached for
	 * the life of the process — this is a static server fact, and
	 * convert_tables_to_innodb() may be called once per migrate() call (every
	 * `migrate( true )`, in particular).
	 *
	 * @return bool
	 */
	private function innodb_available() {
		global $wpdb;
		static $available = null;

		if ( null === $available ) {
			// The SQLite integration has no information_schema.ENGINES table;
			// querying it is a database error, not an answer. No InnoDB there.
			if ( Schema::is_sqlite() ) {
				$available = false;
			} else {
				$support   = $wpdb->get_var( "SELECT SUPPORT FROM information_schema.ENGINES WHERE ENGINE = 'InnoDB'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema introspection (information_schema.ENGINES); no WordPress API reports the server's storage engines, and the answer is kept in a static for the rest of the process.
				$available = in_array( $support, array( 'DEFAULT', 'YES' ), true );
			}
		}

		/**
		 * Filters whether the InnoDB storage engine is available on this
		 * server. Internal/test-only: lets an integration test simulate a
		 * host that lacks InnoDB entirely, without needing to actually run
		 * one.
		 *
		 * @param bool $available Whether InnoDB is available.
		 */
		return (bool) apply_filters( 'vakanssi/schema/innodb_available', $available );
	}

	/**
	 * Delete duplicate rows sharing the same logical key, keeping only the row
	 * with the highest `id` in each group ("keep newest").
	 *
	 * Run before dbDelta() adds a UNIQUE key on columns that previously had
	 * only a plain (non-unique) index: MySQL refuses to add a UNIQUE index
	 * while duplicate values already exist, so offending rows must be
	 * collapsed first.
	 *
	 * @param string $table_name Logical table name (whitelisted via the schema).
	 * @param string $first      First column of the logical key.
	 * @param string $second     Second column of the logical key.
	 * @return void
	 */
	private function collapse_duplicates( $table_name, $first, $second ) {
		global $wpdb;

		// The table may be absent; never run DDL
		// against a table that is not there.
		if ( ! Schema::table_exists( $table_name ) ) {
			return;
		}

		$table = vakanssi_table( $table_name );

		// Deletes every row that has a same-key sibling with a higher id,
		// leaving exactly the highest-id row per group. Every identifier is bound:
		// the table once per alias, each key column once per side of the join.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema migration: deletes duplicate rows from a custom table before dbDelta() adds a UNIQUE key; no WordPress API writes plugin tables.
			$wpdb->prepare(
				'DELETE t1 FROM %i t1 INNER JOIN %i t2 ON t1.%i = t2.%i AND t1.%i = t2.%i AND t1.id < t2.id',
				$table,
				$table,
				$first,
				$first,
				$second,
				$second
			)
		);
	}

	/**
	 * Drop a named index from a plugin table if it currently exists.
	 *
	 * @param string $table_name Logical table name (whitelisted via the schema).
	 * @param string $index      Index (key) name.
	 * @return void
	 */
	private function drop_index_if_exists( $table_name, $index ) {
		global $wpdb;

		// The table may be absent; SHOW INDEX against
		// a missing table would error, so skip it entirely.
		if ( ! Schema::table_exists( $table_name ) ) {
			return;
		}

		$table = vakanssi_table( $table_name );

		// Table name is bound as an identifier; the index name is bound as a value.
		$found = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema introspection (SHOW INDEX) of a custom table during migration; no WordPress API reports a table's indexes.
			$wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index )
		);

		if ( ! empty( $found ) ) {
			// Both the table and the index name are single, non-dotted
			// identifiers, so both bind as %i.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX %i', $table, $index ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema migration: drops an index from a custom table; no WordPress API changes a table's indexes.
		}
	}

	/**
	 * The canonical list of logical table names (without the `wp_vakanssi_`
	 * prefix) the plugin owns. Single source for anything that needs to act on
	 * every custom table — {@see drop_all()}, {@see all_tables_exist()}, and
	 * `Admin\DataReset`.
	 *
	 * @return string[]
	 */
	public static function table_names() {
		return Schema::table_names();
	}

	/**
	 * Drop every plugin table. Used only by uninstall when purge is enabled.
	 *
	 * Purge must be complete, so this drops every table under the plugin's
	 * `{prefix}vakanssi_` namespace, discovered live, not just the ones the
	 * running copy knows about. On a site that once ran a copy with more tables,
	 * those tables (`evaluations`, `candidate_tags`, ...) still hold candidate
	 * data but may be absent from {@see table_names()}; enumerating
	 * by prefix erases them too, so "delete all data on uninstall" leaves no
	 * personal data behind. The prefix is the plugin's own, never user input.
	 *
	 * @return void
	 */
	public function drop_all() {
		global $wpdb;

		$prefix = $wpdb->esc_like( vakanssi_table( '' ) );
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $prefix . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall with purge (uninstall.php is the only caller): lists the tables named with the plugin's prefix; no WordPress API lists tables.

		// Fall back to the known list if the discovery query returned nothing
		// (some hosts restrict SHOW TABLES), so an ordinary site still purges.
		if ( array() === (array) $tables ) {
			$tables = array_map( 'vakanssi_table', self::table_names() );
		}

		foreach ( (array) $tables as $table ) {
			// Identifier is the plugin's own prefixed table name, not user input.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall with purge (uninstall.php is the only caller): drops one of the plugin's own tables; no WordPress API drops tables.
		}

		Schema::flush_table_exists_cache();

		delete_option( 'vakanssi_' . self::OPTION );
	}

	/**
	 * Whether every plugin table currently reports ENGINE=InnoDB. Health-surface
	 * signal (SupportReport, Site Health) — a table stuck on a different engine
	 * (e.g. MyISAM, inherited from a host's server default before
	 * {@see convert_tables_to_innodb()} ran, or one that failed to convert)
	 * means Support\Transaction silently stops protecting writes to it.
	 *
	 * @return bool
	 */
	public function all_tables_innodb() {
		global $wpdb;

		$tables = array();
		foreach ( self::table_names() as $name ) {
			$tables[] = vakanssi_table( $name );
		}
		if ( array() === $tables ) {
			return true;
		}

		$non_innodb = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema check (information_schema.TABLES) of the plugin's own tables for the migration gate and the support report; no WordPress API reports a table's storage engine, and the check must read the live schema.
			$wpdb->prepare(
				'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME IN (' . implode( ', ', array_fill( 0, count( $tables ), '%s' ) ) . ") AND UPPER(ENGINE) != 'INNODB'",
				array_merge( array( DB_NAME ), $tables )
			)
		);

		return 0 === (int) $non_innodb;
	}

	/**
	 * Whether every expected table currently exists. Useful for health checks.
	 *
	 * @return bool
	 */
	public function all_tables_exist() {
		global $wpdb;

		foreach ( self::table_names() as $name ) {
			$table = vakanssi_table( $name );
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema check (SHOW TABLES) for one custom table, for the migration gate and the support report; no WordPress API reports whether a table exists, and the check must read the live schema.
			if ( $found !== $table ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Logical table => the UNIQUE index it must have. Whitelisted, not derived
	 * from user input. Single source for {@see unique_indexes_exist()} and
	 * {@see missing_unique_indexes()} so health surfaces and the migration
	 * gate can never drift apart.
	 *
	 * @return array<string,string>
	 */
	private function expected_unique_indexes() {
		$indexes = array(
			'application_meta' => 'application_meta',
		);

		return $indexes;
	}

	/**
	 * Whether every column in {@see self::REQUIRED_COLUMNS} exists. dbDelta()
	 * can fail to add a column as silently as a table or an index, and the
	 * writers that raise those columns name them in their UPDATE, so the
	 * version is persisted only once they are there (the migration is retried
	 * on the next request until then). Callers must ensure the tables exist
	 * first (all_tables_exist()).
	 *
	 * @return bool
	 */
	public function required_columns_exist() {
		global $wpdb;

		foreach ( self::REQUIRED_COLUMNS as $table_name => $columns ) {
			foreach ( $columns as $column ) {
				$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema check (SHOW COLUMNS) of a custom table for the migration gate; no WordPress API reports a table's columns, and the check must read the live schema.
					$wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', vakanssi_table( $table_name ), $column )
				);
				if ( null === $row ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Whether the schema's duplicate-race-closing UNIQUE indexes currently
	 * exist, and are genuinely unique (not merely present under that name).
	 *
	 * Mirrors {@see all_tables_exist()} at the index level: dbDelta() can
	 * silently fail to add an index just as it can silently fail to create or
	 * repair a table, so migrate() only persists the schema version when both
	 * checks hold. Callers must ensure the tables themselves exist first
	 * (all_tables_exist()) — SHOW INDEX against a missing table errors.
	 *
	 * @return bool
	 */
	public function unique_indexes_exist() {
		return array() === $this->missing_unique_indexes();
	}

	/**
	 * The UNIQUE indexes from {@see expected_unique_indexes()} that are
	 * currently missing (or present under that name but not genuinely
	 * UNIQUE). Health surfaces use this to name exactly which safeguard is
	 * absent instead of exposing only an opaque boolean.
	 *
	 * Callers must ensure the tables themselves exist first
	 * (all_tables_exist()) — SHOW INDEX against a missing table errors.
	 *
	 * @return string[] Missing index names (e.g. `application_meta`).
	 */
	public function missing_unique_indexes() {
		global $wpdb;

		$missing = array();

		foreach ( $this->expected_unique_indexes() as $table_name => $index ) {
			$table = vakanssi_table( $table_name );
			$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema check (SHOW INDEX) of a custom table for the migration gate and the health screens; no WordPress API reports a table's indexes, and the check must read the live schema.
				$wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index )
			);

			if ( null === $row || '0' !== (string) $row->Non_unique ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL's own SHOW INDEX column name.
				$missing[] = $index;
			}
		}

		return $missing;
	}
}
