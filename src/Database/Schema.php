<?php
/**
 * Custom-table schema definitions.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Single source of truth for the plugin's custom database tables.
 *
 * High-volume relational entities live in dedicated, indexed tables (rather than
 * post meta) — the same reasoning behind WooCommerce's High-Performance Order
 * Storage. Measured, that keeps the admin comfortable to roughly 10k–50k
 * applications. It does not fall over above that, but it stops being fast: at
 * 100k the default inbox takes 592 ms and the dashboard 1.08 s.
 *
 * SQL is formatted for {@see dbDelta()}: two spaces after PRIMARY KEY, lowercase
 * column types, one definition per line. Datetime columns are nullable and set in
 * PHP (GMT) to stay portable across MySQL strict-mode configurations.
 */
class Schema {

	/**
	 * Schema revision. Bump when table definitions change so the migrator re-runs.
	 *
	 * Version 20: `candidates` gains `KEY updated_at (updated_at)`. The
	 * board's live updates also select the applications of candidates
	 * changed since the last sync, since a contact-only write changes no
	 * application row.
	 *
	 * Version 19: `applications` gains `stage_version`, a counter every write of
	 * `stage_id` or `status` raises by one in the same UPDATE
	 * ({@see \Vakanssi\Database\Repositories\ApplicationRepository}). The
	 * board orders stage changes by it: `updated_at` has one-second
	 * resolution, so two writes in one second could not be told apart.
	 *
	 * Versions 18 and 17 changed no table in CORE_TABLES.
	 *
	 * v16: `applications` gains `KEY status_created (status,created_at)`.
	 * Every Hiring HQ aggregate filters on `status` alone, and the only index
	 * carrying `status` was `job_status (job_id,status)`, whose leftmost column
	 * is `job_id` — so `WHERE status = 'active'` could use it only as a covering
	 * full-index scan, and `MIN(created_at) WHERE status = 'active'` fell back to
	 * `type=ALL`. Measured over 20,000 applications, the aging query read every
	 * row; the new index turns it into a single seek.
	 *
	 * v15 gave every CREATE TABLE an explicit `ENGINE=InnoDB` (a MyISAM-default
	 * host previously inherited MyISAM, silently defeating every
	 * `Support\Transaction` — atomic services became non-atomic no-ops).
	 * `dbDelta()` never rewrites an EXISTING table's engine, so that bump also
	 * triggers {@see \Vakanssi\Database\Migrator}'s explicit, idempotent
	 * `ALTER TABLE ... ENGINE=InnoDB` conversion step for upgrades.
	 */
	const VERSION = '20';

	/**
	 * Per-request cache for {@see table_exists()}. Logical name => bool.
	 *
	 * @var array<string, bool>
	 */
	private static $table_exists_cache = array();

	/**
	 * Tables created on top of CORE_TABLES, when this copy of the plugin has any.
	 *
	 * Code that deletes by table name never keys off this list: the application
	 * cascade and the data reset ask {@see table_exists()} at runtime, so they
	 * clear whatever plugin tables a site physically holds, whether or not this
	 * copy creates them.
	 *
	 * @return string[]
	 */
	public static function extra_tables() {
		$extra = array();
		return $extra;
	}

	/**
	 * Logical table names of the tables every copy of the plugin creates.
	 *
	 * Factored out of {@see table_names()} so {@see known_table_names()} below
	 * can reuse it without duplicating the literal list.
	 *
	 * @var string[]
	 */
	private const CORE_TABLES = array(
		'candidates',
		'applications',
		'application_meta',
		'stages',
		'notes',
		'activity',
		'emails',
		'files',
		'stage_events',
		'interviews',
	);

	/**
	 * Logical table names (without the `{$wpdb->prefix}vakanssi_` prefix).
	 *
	 * CORE_TABLES plus {@see extra_tables()}: the tables this copy of the plugin
	 * creates and expects to find.
	 *
	 * @return string[]
	 */
	public static function table_names() {
		return array_merge( self::CORE_TABLES, self::extra_tables() );
	}

	/**
	 * Every logical table name the plugin has ever shipped,
	 * regardless of the current build.
	 *
	 * Unlike {@see table_names()}, this is NOT filtered through
	 * {@see extra_tables()}. Code that deletes by table name ({@see
	 * \Vakanssi\Modules\Pipeline\ApplicationService::delete()}, {@see
	 * \Vakanssi\Admin\DataReset}) deliberately looks up
	 * extra tables by their logical name so a site that once had them
	 * still has its leftover candidate data removed, guarding on {@see
	 * table_exists()} at runtime rather than on this list. Do NOT
	 * collapse this into {@see table_names()}: that one intentionally leaves
	 * out the extra tables when they are not included (it drives table creation),
	 * while this one must stay complete so `vakanssi_table()`'s allowlist
	 * assertion never misclassifies that legitimate lookup as an
	 * unknown name.
	 *
	 * Memoised in a static: unlike {@see table_names()}/{@see extra_tables()} this
	 * list is not filtered and does not depend on the build, so the same array
	 * is correct for the whole request. `vakanssi_table()` calls this (via
	 * `in_array()`) on every table-name resolution, the plugin's hottest
	 * helper, so rebuilding the 14-element array on every call was pure waste.
	 *
	 * @return string[]
	 */
	public static function known_table_names() {
		static $names = null;

		if ( null === $names ) {
			$names = array_merge( self::CORE_TABLES, array( 'evaluations', 'candidate_tags', 'webhook_deliveries', 'presence' ) );
		}

		return $names;
	}

	/**
	 * Whether a plugin table physically exists right now.
	 *
	 * Code that deletes by table name calls this before touching a table this
	 * copy may not have created: a fresh install never created it and must
	 * skip silently, while a site that once ran a copy with that table still
	 * has it, with data, and must still clear it. Result is cached for the request
	 * because one request asks about the same handful of tables repeatedly; the
	 * cache is flushed whenever the migrator creates or drops tables (and via
	 * {@see flush_table_exists_cache()} in tests).
	 *
	 * @param string $logical_name Logical table name (without the prefix).
	 * @return bool
	 */
	public static function table_exists( $logical_name ) {
		global $wpdb;

		$logical_name = (string) $logical_name;

		if ( ! array_key_exists( $logical_name, self::$table_exists_cache ) ) {
			$table                                     = vakanssi_table( $logical_name );
			$found                                     = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- SHOW TABLES for one custom table; no WordPress API reports whether a table exists, and the answer is cached for the request in $table_exists_cache.
			self::$table_exists_cache[ $logical_name ] = ( (string) $found === (string) $table );
		}

		/**
		 * Filters whether a plugin table is considered present.
		 *
		 * Internal/test-only: the WordPress test suite blocks dropping a real
		 * table, so a test cannot make an extra table physically absent to exercise
		 * the GDPR code's fresh-install branch. This lets it simulate that.
		 * Not part of the v1 contract; do not build on it.
		 *
		 * @param bool   $exists       Whether the table physically exists.
		 * @param string $logical_name Logical table name.
		 */
		return (bool) apply_filters( 'vakanssi/schema/table_exists', self::$table_exists_cache[ $logical_name ], $logical_name );
	}

	/**
	 * Whether WordPress is running on the SQLite Database Integration
	 * (WordPress Playground, and the feature plugin of the same name) rather
	 * than MySQL or MariaDB.
	 *
	 * The integration's db.php drop-in swaps $wpdb for its WP_SQLite_DB class
	 * when (and only when) `DB_ENGINE` is defined as 'sqlite'. The class is the
	 * test, not the constant: it is what actually runs the queries, so a stray
	 * `DB_ENGINE` without the drop-in still reads as MySQL. Production support
	 * for SQLite is not a goal; this exists so the MySQL-only statements
	 * (information_schema.ENGINES, `SELECT @@autocommit`, SUBSTRING_INDEX and
	 * LAST_INSERT_ID(expr) in Support\RateCounter) get SQLite-safe branches
	 * instead of printing database errors there.
	 *
	 * @param object|null $db The connection to ask about; null means the global $wpdb.
	 * @return bool
	 */
	public static function is_sqlite( $db = null ) {
		if ( null === $db ) {
			global $wpdb;
			$db = $wpdb;
		}

		return is_a( $db, 'WP_SQLite_DB' );
	}

	/**
	 * Drop the {@see table_exists()} cache. Called by the migrator after it creates
	 * or drops tables, and by tests that stand tables up or tear them down.
	 *
	 * @return void
	 */
	public static function flush_table_exists_cache() {
		self::$table_exists_cache = array();
	}

	/**
	 * Build the full CREATE TABLE statements, keyed by logical table name.
	 *
	 * `dbDelta()` parses this SQL as text to diff it against the live schema; it
	 * is never executed via `$wpdb->query()`. It needs the bare, unquoted table
	 * name, so `%i` cannot be used. The name comes from `Schema::table_names()`
	 * via `vakanssi_table()`, a fixed code-supplied list.
	 *
	 * @return array<string, string>
	 */
	public static function definitions() {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$defs            = array();

		// Candidates — one row per person; the CRM core. Identity/dedup is on the
		// NORMALIZED email (nullable so email-less candidates are allowed; MySQL
		// permits multiple NULLs in a unique index). `email` keeps the display value.
		$table              = vakanssi_table( 'candidates' );
		$defs['candidates'] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			email varchar(191) NOT NULL DEFAULT '',
			email_normalized varchar(191) NULL DEFAULT NULL,
			first_name varchar(191) NOT NULL DEFAULT '',
			last_name varchar(191) NOT NULL DEFAULT '',
			phone varchar(64) NOT NULL DEFAULT '',
			location varchar(191) NOT NULL DEFAULT '',
			source varchar(64) NOT NULL DEFAULT '',
			meta longtext NULL,
			details_version bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NULL DEFAULT NULL,
			updated_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY email_normalized (email_normalized),
			KEY created_at (created_at),
			KEY updated_at (updated_at)
		) ENGINE=InnoDB {$charset_collate};";

		// Applications — the high-velocity entity. Indexed for inbox/pipeline queries.
		$table                = vakanssi_table( 'applications' );
		$defs['applications'] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			job_id bigint(20) unsigned NOT NULL DEFAULT 0,
			job_title varchar(255) NOT NULL DEFAULT '',
			candidate_id bigint(20) unsigned NOT NULL DEFAULT 0,
			stage_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(32) NOT NULL DEFAULT 'active',
			source varchar(64) NOT NULL DEFAULT '',
			rating tinyint(3) unsigned NOT NULL DEFAULT 0,
			assigned_to bigint(20) unsigned NOT NULL DEFAULT 0,
			payload longtext NULL,
			consent_given tinyint(1) NOT NULL DEFAULT 0,
			consent_basis varchar(64) NOT NULL DEFAULT '',
			consent_at datetime NULL DEFAULT NULL,
			retention_until datetime NULL DEFAULT NULL,
			anonymized_at datetime NULL DEFAULT NULL,
			details_version bigint(20) unsigned NOT NULL DEFAULT 0,
			stage_version bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NULL DEFAULT NULL,
			updated_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY job_status (job_id,status),
			KEY status_created (status,created_at),
			KEY candidate_id (candidate_id),
			KEY stage_id (stage_id),
			KEY assigned_to (assigned_to),
			KEY retention_until (retention_until),
			KEY created_at (created_at),
			KEY updated_at (updated_at)
		) ENGINE=InnoDB {$charset_collate};";

		// Application meta — queryable custom fields without postmeta bloat.
		// `application_meta` (v11) is UNIQUE — closes the race where
		// ApplicationMetaRepository::set()'s delete-then-insert is not atomic
		// under concurrent requests and can leave duplicate rows for the same
		// key. New name (not a retyped `application_key`): dbDelta cannot
		// retype an existing index, only add or (via Migrator::pre_migrate())
		// explicitly drop one.
		$table                    = vakanssi_table( 'application_meta' );
		$defs['application_meta'] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			application_id bigint(20) unsigned NOT NULL DEFAULT 0,
			meta_key varchar(191) NOT NULL DEFAULT '',
			meta_value longtext NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY application_meta (application_id,meta_key)
		) ENGINE=InnoDB {$charset_collate};";

		// Pipeline stages — configurable per job (job_id = 0 means a template).
		$table          = vakanssi_table( 'stages' );
		$defs['stages'] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			job_id bigint(20) unsigned NOT NULL DEFAULT 0,
			name varchar(191) NOT NULL DEFAULT '',
			slug varchar(191) NOT NULL DEFAULT '',
			position int(11) NOT NULL DEFAULT 0,
			type varchar(32) NOT NULL DEFAULT 'open',
			color varchar(16) NOT NULL DEFAULT '',
			created_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY job_slug (job_id,slug),
			KEY job_position (job_id,position)
		) ENGINE=InnoDB {$charset_collate};";

		// Internal notes & @mentions.
		$table         = vakanssi_table( 'notes' );
		$defs['notes'] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			application_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			body longtext NULL,
			mentions longtext NULL,
			created_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY application_created (application_id,created_at)
		) ENGINE=InnoDB {$charset_collate};";

		// Activity / audit log — compliance and history.
		$table            = vakanssi_table( 'activity' );
		$defs['activity'] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			entity_type varchar(32) NOT NULL DEFAULT '',
			entity_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			action varchar(64) NOT NULL DEFAULT '',
			changes longtext NULL,
			ip_address varchar(45) NOT NULL DEFAULT '',
			created_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY entity (entity_type,entity_id),
			KEY user_id (user_id),
			KEY created_at (created_at),
			KEY action (action)
		) ENGINE=InnoDB {$charset_collate};";

		// Email log — deliverability tracking & dedup.
		$table          = vakanssi_table( 'emails' );
		$defs['emails'] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			application_id bigint(20) unsigned NOT NULL DEFAULT 0,
			template varchar(64) NOT NULL DEFAULT '',
			dedupe_key varchar(191) NULL DEFAULT NULL,
			recipient varchar(191) NOT NULL DEFAULT '',
			subject text NULL,
			status varchar(32) NOT NULL DEFAULT '',
			error text NULL,
			sent_at datetime NULL DEFAULT NULL,
			created_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY dedupe_key (dedupe_key),
			KEY application_id (application_id),
			KEY status (status)
		) ENGINE=InnoDB {$charset_collate};";

		// Files — CV/attachment metadata; bytes live in protected storage.
		$table         = vakanssi_table( 'files' );
		$defs['files'] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			application_id bigint(20) unsigned NOT NULL DEFAULT 0,
			candidate_id bigint(20) unsigned NOT NULL DEFAULT 0,
			attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
			path varchar(255) NOT NULL DEFAULT '',
			filename varchar(255) NOT NULL DEFAULT '',
			mime varchar(100) NOT NULL DEFAULT '',
			size bigint(20) unsigned NOT NULL DEFAULT 0,
			hash varchar(64) NOT NULL DEFAULT '',
			created_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY application_id (application_id),
			KEY candidate_id (candidate_id)
		) ENGINE=InnoDB {$charset_collate};";

		// Stage-transition event log: one row per application `created` (entered
		// the pipeline) or `moved` (stage change). Rows are purged with their
		// application.
		$table                = vakanssi_table( 'stage_events' );
		$defs['stage_events'] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			application_id bigint(20) unsigned NOT NULL DEFAULT 0,
			job_id bigint(20) unsigned NOT NULL DEFAULT 0,
			from_stage_id bigint(20) unsigned NOT NULL DEFAULT 0,
			to_stage_id bigint(20) unsigned NOT NULL DEFAULT 0,
			event_type varchar(32) NOT NULL DEFAULT '',
			status varchar(32) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY application_id (application_id),
			KEY created_at (created_at),
			KEY to_stage_created (to_stage_id,created_at),
			KEY event_type_created (event_type,created_at)
		) ENGINE=InnoDB {$charset_collate};";

		// Interviews — fixed-time interviews and calendar invites, part of the
		// Interviews module (InterviewService writes this table on every
		// schedule). `ics_uid`/`sequence` keep calendar invites stable across
		// reschedules and cancellations; `token` is generated per row for the
		// invite's UID. `slots` stays NULL for a fixed-time interview.
		//
		// `candidate_name`/`candidate_email` are a WRITE-ONCE SNAPSHOT of who the
		// interview was booked for, never the send-time recipient: nothing
		// updates them after the insert, while `candidates.email` stays editable
		// for the record's whole life. Outbound mail resolves the live identity
		// from `candidate_id` and falls back to this snapshot only when the
		// candidate row has gone. See
		// {@see \Vakanssi\Modules\Interviews\InterviewService::candidate_recipient()}.
		$table              = vakanssi_table( 'interviews' );
		$defs['interviews'] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			application_id bigint(20) unsigned NOT NULL DEFAULT 0,
			candidate_id bigint(20) unsigned NOT NULL DEFAULT 0,
			job_title varchar(255) NOT NULL DEFAULT '',
			organizer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			interviewers longtext NULL,
			title varchar(191) NOT NULL DEFAULT '',
			stage_id bigint(20) unsigned NOT NULL DEFAULT 0,
			mode varchar(32) NOT NULL DEFAULT 'video',
			location varchar(255) NOT NULL DEFAULT '',
			status varchar(32) NOT NULL DEFAULT 'scheduled',
			scheduled_at datetime NULL DEFAULT NULL,
			duration smallint(5) unsigned NOT NULL DEFAULT 45,
			slots longtext NULL,
			token varchar(64) NOT NULL DEFAULT '',
			candidate_name varchar(191) NOT NULL DEFAULT '',
			candidate_email varchar(191) NOT NULL DEFAULT '',
			ics_uid varchar(191) NOT NULL DEFAULT '',
			sequence smallint(5) unsigned NOT NULL DEFAULT 0,
			notes longtext NULL,
			created_at datetime NULL DEFAULT NULL,
			updated_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY application_id (application_id),
			KEY token (token),
			KEY scheduled_at (scheduled_at)
		) ENGINE=InnoDB {$charset_collate};";

		// Emit only the tables table_names() lists. Order follows $defs, which is
		// built in table_names() order.
		return array_intersect_key( $defs, array_flip( self::table_names() ) );
	}
}
