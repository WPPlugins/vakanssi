<?php
/**
 * Competitor-import module.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import;

use Vakanssi\Core\Container;
use Vakanssi\Core\Modules\AbstractModule;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One-click migration from other hiring plugins: detects competitor data
 * (even when the source plugin is deactivated), then imports jobs from every
 * supported source in resumable, idempotent batches — plus applications,
 * candidates, and resume files from the sources that track them (WP Job
 * Openings, Simple Job Board; WP Job Manager's free core is jobs-only).
 * Smooth switching is the whole point.
 *
 * Depends on Jobs (imported jobs are `vakanssi_job` posts) and Pipeline
 * (applications land in mapped pipeline stages).
 */
final class ImportModule extends AbstractModule {

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'import';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'Import', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description() {
		return __( 'Import jobs from other hiring plugins (and, where the source supports it, applications and resumes) without touching the source data.', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies() {
		return array( 'jobs', 'pipeline' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot( Container $container ) {
		( new ImportPage() )->register();

		// Candidates and applications from another applicant tracking system.
		// Its clean-up and eraser are wired by the core
		// (Ats\AtsStore::register_upkeep()), so they outlive this module.
		( new Ats\AtsImportPage() )->register();
	}
}
