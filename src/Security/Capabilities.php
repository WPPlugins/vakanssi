<?php
/**
 * Capability & role-map definitions.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Declares the plugin's custom capabilities and how they map to roles.
 *
 * Capabilities are intentionally granular so the product can express a real
 * hiring org: reviewers who can move candidates but not delete them, and
 * HR who can export candidate data.
 */
class Capabilities {

	/** View the candidate inbox and application records. */
	const VIEW_APPLICATIONS = 'vakanssi_view_applications';

	/** Edit an application (notes, stage moves, fields). */
	const EDIT_APPLICATION = 'vakanssi_edit_application';

	/** Permanently delete an application. */
	const DELETE_APPLICATION = 'vakanssi_delete_application';

	/** Configure pipeline stages (add/rename/reorder). */
	const MANAGE_PIPELINE = 'vakanssi_manage_pipeline';

	/** Move a candidate across pipeline stages. */
	const MOVE_APPLICATION = 'vakanssi_move_application';

	/** Rate and evaluate an application. */
	const EVALUATE_APPLICATION = 'vakanssi_evaluate_application';

	/** Schedule, reschedule, or cancel interviews on an application. */
	const SCHEDULE_INTERVIEW = 'vakanssi_schedule_interview';

	/** Post internal notes on an application. */
	const COLLABORATE = 'vakanssi_collaborate';

	/** Create/edit/publish job postings. */
	const MANAGE_JOBS = 'vakanssi_manage_jobs';

	/**
	 * View reports.
	 *
	 * @deprecated As a *gate* on the Hiring HQ screen (2026-07-09): the Hiring
	 * dashboard is gated by VIEW_APPLICATIONS. The constant and its role grants
	 * are retained for back-compat and any external consumers; do not remove.
	 */
	const VIEW_REPORTS = 'vakanssi_view_reports';

	/** Export candidate data (CSV / personal-data export). */
	const EXPORT_DATA = 'vakanssi_export_data';

	/** Manage plugin settings and modules. */
	const MANAGE_SETTINGS = 'vakanssi_manage_settings';

	/**
	 * Every custom capability this plugin installs.
	 *
	 * @return string[]
	 */
	public function all() {
		$caps = array(
			self::VIEW_APPLICATIONS,
			self::EDIT_APPLICATION,
			self::DELETE_APPLICATION,
			self::MANAGE_PIPELINE,
			self::MOVE_APPLICATION,
			self::EVALUATE_APPLICATION,
			self::SCHEDULE_INTERVIEW,
		);
		return array_merge(
			$caps,
			array(
				self::COLLABORATE,
				self::MANAGE_JOBS,
				self::VIEW_REPORTS,
				self::EXPORT_DATA,
				self::MANAGE_SETTINGS,
			)
		);
	}

	/**
	 * Capabilities the plugin owns but does not install: ones an earlier or
	 * other copy of the plugin may have granted, so role sync and uninstall
	 * still remove them.
	 *
	 * @return string[]
	 */
	public function retired() {
		return array_values( array_diff( array( 'vakanssi_manage_talent_pool' ), $this->all() ) );
	}

	/**
	 * Role => capability map for the plugin's custom roles.
	 *
	 * Administrators receive every capability separately (see {@see Roles}).
	 *
	 * @return array<string, array{label: string, caps: string[]}>
	 */
	public function role_map() {
		return array(
			'vakanssi_recruiter'      => array(
				'label' => __( 'Recruiter', 'vakanssi' ),
				'caps'  => array(
					self::VIEW_APPLICATIONS,
					self::EDIT_APPLICATION,
					self::MOVE_APPLICATION,
					self::EVALUATE_APPLICATION,
					self::SCHEDULE_INTERVIEW,
					self::COLLABORATE,
					// No MANAGE_PIPELINE: configuring stages is org structure
					// (HR/admin). Its only UI is a Settings tab, and Settings
					// needs MANAGE_SETTINGS — a role granted MANAGE_PIPELINE
					// without it holds a cap with no reachable screen
					// (RolesScreenAccessTest enforces the pairing).
					self::MANAGE_JOBS,
					self::VIEW_REPORTS,
					// Core cap, not plugin-owned (never reconciled away): the
					// job editor's featured-image / media frame needs it, so
					// every role holding MANAGE_JOBS gets it.
					'upload_files',
				),
			),
			'vakanssi_hiring_manager' => array(
				'label' => __( 'Hiring Manager', 'vakanssi' ),
				'caps'  => array(
					self::VIEW_APPLICATIONS,
					self::MOVE_APPLICATION,
					self::EVALUATE_APPLICATION,
					self::SCHEDULE_INTERVIEW,
					self::COLLABORATE,
					self::VIEW_REPORTS,
				),
			),
			'vakanssi_hr'             => array(
				'label' => __( 'HR / Compliance', 'vakanssi' ),
				'caps'  => array(
					self::VIEW_APPLICATIONS,
					self::EDIT_APPLICATION,
					self::DELETE_APPLICATION,
					self::MANAGE_PIPELINE,
					self::MOVE_APPLICATION,
					self::EVALUATE_APPLICATION,
					self::SCHEDULE_INTERVIEW,
					self::COLLABORATE,
					self::MANAGE_JOBS,
					self::VIEW_REPORTS,
					self::EXPORT_DATA,
					self::MANAGE_SETTINGS,
					// Core cap for the job editor's media frame — see the
					// recruiter entry.
					'upload_files',
				),
			),
		);
	}
}
