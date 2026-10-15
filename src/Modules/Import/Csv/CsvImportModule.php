<?php
/**
 * CSV job import module.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Csv;

use Vakanssi\Core\Container;
use Vakanssi\Core\Modules\AbstractModule;
use Vakanssi\Modules\Import\CsvImportPage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the CSV job importer admin screen. Needs the Jobs module.
 */
final class CsvImportModule extends AbstractModule {

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'csv_import';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'CSV Import', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description() {
		return __( 'Bulk-import jobs from a CSV file: upload, map columns, and publish.', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies() {
		return array( 'jobs' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot( Container $container ) {
		( new CsvImportPage() )->register();
	}
}
