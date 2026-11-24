<?php
/**
 * The manifest of everything this plugin stores outside its own tables.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Core\Uninstall;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One place that names every option row, meta key and scheduled event Vakanssi
 * writes, so `uninstall.php` and the test that polices it read the same list.
 *
 * ## Why string literals and not class constants
 *
 * Almost every name below exists as a constant on the class that writes it, and
 * referencing the constant would be the obvious thing to do. It cannot be done
 * here: roughly half the writers belong to modules that a site may not have
 * installed, and uninstall must still clear what they left behind. A constant
 * of an absent class in this file would be a hard fatal on every such site
 * that deletes the plugin.
 *
 * The binding back to those constants is therefore enforced by
 * `tests/Integration/UninstallCleanupTest.php`, which runs against the full
 * tree: it scans `src/` for every option and meta name the plugin can write,
 * resolving `self::CONST` and `Class::CONST` arguments, and fails when one is
 * not covered here. A name added anywhere in the codebase fails that test
 * rather than leaking onto user sites.
 *
 * ## What is NOT here
 *
 * Custom tables ({@see \Vakanssi\Database\Schema::table_names()}), roles and
 * capabilities ({@see \Vakanssi\Security\Roles::uninstall()}) and the protected
 * storage directory ({@see \Vakanssi\Security\ProtectedStorage::delete_storage()})
 * already have their own registries; uninstall calls those directly.
 *
 * @internal Not part of the public API.
 */
final class Inventory {

	/**
	 * The `vakanssi_job` post type. Repeated as a literal (rather than
	 * `JobPostType::POST_TYPE`) only so this file stays loadable whichever
	 * modules are present; the test asserts the two agree.
	 */
	const POST_TYPE = 'vakanssi_job';

	/**
	 * Every fully-qualified option name the plugin writes with a fixed name.
	 *
	 * Dynamically-named options are handled by {@see option_prefixes()}.
	 *
	 * @return string[]
	 */
	public static function options() {
		return array(
			// Core lifecycle + install bookkeeping.
			'vakanssi_settings',
			'vakanssi_version',
			'vakanssi_schema_version',
			'vakanssi_schema_tables',
			'vakanssi_upgraded_tables',
			'vakanssi_roles_version',
			'vakanssi_modules',
			'vakanssi_installed_at',
			'vakanssi_onboarded',
			'vakanssi_careers_page_id',
			'vakanssi_flush_rewrites',
			'vakanssi_rewrite_modules',
			'vakanssi_sample_content',
			'vakanssi_sample_hidden_on_upgrade',
			// Whether setup was already complete when the Getting-started
			// storage step arrived (Admin::STORAGE_STEP_EXEMPT_OPTION).
			'vakanssi_checklist_storage_exempt',

			// Protected storage. `vakanssi_storage_dir` is no longer written;
			// builds before 0.37.10 recorded the folder there, so it is still
			// removed on uninstall.
			'vakanssi_storage_protected',
			'vakanssi_storage_http_verified',
			'vakanssi_storage_verified_at',
			'vakanssi_storage_dir',
			// The VAKANSSI_STORAGE_DIR roots used, so a CV left under the
			// previous one is still found (ProtectedStorage::ROOTS_OPTION).
			'vakanssi_storage_roots',

			// One-shot upgrade-repair bookkeeping: completion flags that keep a
			// re-fired vakanssi/upgraded cheap, plus the cursors an interrupted
			// run resumes from.
			'vakanssi_stage_events_backfilled',
			'vakanssi_legacy_orphans_purged',
			'vakanssi_legacy_answers_scrubbed',
			'vakanssi_legacy_answers_scrub_cursor',
			'vakanssi_location_terms_backfilled',

			// Cron bookkeeping timestamps.
			'vakanssi_cron_last_purge',
			'vakanssi_cron_last_webhook_cleanup',
			'vakanssi_cron_last_webhook_retry',
			'vakanssi_cron_last_expiry_purge',

			// Module settings. Several of these carry secrets (signing secrets,
			// captcha private keys) and must never survive a delete.
			'vakanssi_email_settings',
			'vakanssi_email_templates_custom',
			'vakanssi_email_automation_rules',
			'vakanssi_webhooks',
			// Whether AI assistants may read candidate details.
			'vakanssi_abilities',
			'vakanssi_antispam',
			// The per-provider "these keys were verified" cache written beside
			// vakanssi_antispam. A separate row, so the exact-name delete of
			// vakanssi_antispam never reached it.
			'vakanssi_antispam_verified',
			'vakanssi_collaboration',
			'vakanssi_scheduling',
			'vakanssi_scorecards',
			// Saved only through options.php, so the uninstall test's source
			// scan missed it until it read register_setting() too.
			'vakanssi_scorecards_blind',
			'vakanssi_screening_default',

			// A one-time alert's "already emailed" latch, and a notice's per-user
			// dismissals.
			'vakanssi_scoping_lapse_alerted',
			'vakanssi_scoping_notice_dismissed',

			// The lapse notice's per-user dismissals, and the id it last saw.
			// Listed in every build: a site that switched builds still gets
			// them removed.
			'vakanssi_lapse_last_id',
			'vakanssi_lapse_notice_dismissed',
			// What the renewal grace last asked the SDK to sync, and when.
			'vakanssi_renewal_grace_sync',

			// Durable audit record of a prior "Remove all applicant data" run.
			'vakanssi_last_data_reset',

			// Core's hierarchical-taxonomy child caches, auto-created for our two
			// taxonomies by _get_term_hierarchy(). Core never cleans them up when
			// the taxonomy that created them disappears.
			'vakanssi_department_children',
			'vakanssi_location_children',
		);
	}

	/**
	 * Prefixes for options whose full name is computed at runtime, so no
	 * exhaustive list can reach them.
	 *
	 * - `vakanssi_import_`: per-source import bookkeeping
	 *   (`_state_{source}`, `_log_{source}`, `_map_{source}`, `_lock_{source}`,
	 *   `_cleanup_{source}` while old CV files are being deleted, and
	 *   `_check_{source}[_user_{id}]` holding a check of those files), and the
	 *   ATS candidate import's per-user state and lock (`_ats_state_{id}`,
	 *   `_lock_ats_user_{id}`).
	 * - `vakanssi_csv_import_lock_`: held only while a CSV import runs; survives
	 *   an uninstall if the run was interrupted.
	 * - `vakanssi_stage_events_backfill_`: cursor/ceiling from an interrupted
	 *   stage-events backfill.
	 * - `vakanssi_rc_`: the apply form's atomic rate-limit counters, one row per
	 *   client IP per window ({@see \Vakanssi\Support\RateCounter}). Option rows
	 *   rather than transients precisely so they can be incremented atomically,
	 *   so the transient sweep never sees them.
	 *
	 * @return string[]
	 */
	public static function option_prefixes() {
		return array(
			'vakanssi_import_',
			'vakanssi_csv_import_lock_',
			'vakanssi_stage_events_backfill_',
			'vakanssi_rc_',
		);
	}

	/**
	 * User meta keys the plugin writes: saved view preferences and dismissed
	 * or snoozed admin notices.
	 *
	 * Pure interface preference state with no content value, so uninstall
	 * removes these unconditionally rather than gating them behind the
	 * data-purge opt-in.
	 *
	 * @return string[]
	 */
	public static function user_meta_keys() {
		return array(
			'vakanssi_candidates_view',
			'vakanssi_candidates_group',
			'vakanssi_dismissed_legacy_block_archive',
			'vakanssi_dismissed_legacy_block_job_pages',
			'vakanssi_import_notice_dismissed',
			'vakanssi_import_notice_snoozed_until',
			'vakanssi_dismissed_setting_notices',
			'vakanssi_storage_notice_snoozed',
			'vakanssi_legacy_files_snoozed',
			'vakanssi_review_prompt',
		);
	}

	/**
	 * Per-user screen state WordPress core creates for the plugin's post type.
	 *
	 * Nothing in `src/` writes these; core does, the first time a user collapses
	 * a meta box, reorders the job editor, or hides a column on the job list.
	 * They are still rows the plugin caused to exist, and they outlive it.
	 *
	 * Some are stored with `update_user_option()`, which prefixes the key with
	 * the blog prefix, and some with plain `update_user_meta()`, which does not,
	 * so uninstall deletes both spellings of each.
	 *
	 * @return string[] Unprefixed key names.
	 */
	public static function post_type_screen_meta_keys() {
		return array(
			'closedpostboxes_' . self::POST_TYPE,
			'metaboxhidden_' . self::POST_TYPE,
			'meta-box-order_' . self::POST_TYPE,
			'screen_layout_' . self::POST_TYPE,
			'edit_' . self::POST_TYPE . '_per_page',
			'manage_edit-' . self::POST_TYPE . '_columnshidden',
		);
	}

	/**
	 * Prefix owned by every post meta key the plugin writes: the job fields, any
	 * per-job question set, the importer's provenance markers, and the sample-data
	 * flag.
	 *
	 * A prefix rather than a list because the job field set grows, and a
	 * forgotten entry is exactly the drift this whole file exists to stop.
	 * `_vakanssi_` is unambiguous namespace ownership; nothing else writes it.
	 *
	 * @return string
	 */
	public static function post_meta_prefix() {
		return '_vakanssi_';
	}

	/**
	 * Post meta the setup wizard writes on the careers page it creates itself.
	 *
	 * The one page the purge opt-in removes (to the Trash): uninstall.php trashes
	 * the connected careers page only when this mark holds that page's own ID.
	 * A page the site owner picked from their own pages never gets it, and a
	 * duplicate (duplicating tools copy every meta key) carries a value naming
	 * the original, so it is kept. Inside the `_vakanssi_` prefix, so the
	 * purge's meta sweep removes the mark afterwards.
	 */
	const CREATED_PAGE_META = '_vakanssi_created_page';

	/**
	 * Term meta keys the plugin writes on its own taxonomy terms.
	 *
	 * @return string[]
	 */
	public static function term_meta_keys() {
		return array(
			// The ISO country code attached to a location term.
			'vakanssi_country',
		);
	}

	/**
	 * The plugin's taxonomies.
	 *
	 * Listed for the record, not for deletion: their terms are the site owner's
	 * content. See the note on {@see \vakanssi_uninstall_clean_site()} for
	 * what the purge opt-in does and does not cover.
	 *
	 * @return string[]
	 */
	public static function taxonomies() {
		return array( 'vakanssi_department', 'vakanssi_location' );
	}

	/**
	 * Every recurring event the plugin schedules.
	 *
	 * Deactivation already clears these ({@see \Vakanssi\Core\Deactivator}), and
	 * WordPress deactivates before it deletes, but uninstall must not depend on
	 * that: on a large network deactivation deliberately skips walking every
	 * site, and `delete_plugins()` also runs against a plugin that was already
	 * inactive when a stray schedule was written.
	 *
	 * @return string[]
	 */
	public static function cron_hooks() {
		// The one list here that is NOT duplicated as literals: Deactivator is
		// core and always present, and uninstall clearing a different set from
		// the one deactivation schedules would be its own bug.
		return \Vakanssi\Core\Deactivator::CRON_HOOKS;
	}
}
