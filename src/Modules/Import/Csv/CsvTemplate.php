<?php
/**
 * Downloadable CSV import template. Pure-ish (uses the Csv escape helper).
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Csv;

use Vakanssi\Support\Csv;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Emits the example CSV a user downloads to see the expected columns.
 */
final class CsvTemplate {

	const FILENAME = 'vakanssi-jobs-template.csv';

	/**
	 * The template's header and example rows, each cell formula-escaped.
	 *
	 * Streamed by CsvImportPage::handle_template() through CsvDownload::stream(),
	 * the same transport as every other CSV the plugin sends.
	 *
	 * @return array<int, array<int, string>>
	 */
	public static function rows() {
		$rows = array(
			array( 'Title', 'Description', 'Department', 'Location', 'Type', 'Salary', 'Currency', 'Unit', 'Apply URL', 'Remote', 'Expiry' ),
			array( 'Senior Engineer', 'Build and ship features.', 'Engineering', 'Berlin', 'Full Time', '85000', 'EUR', 'YEAR', 'https://example.com/apply', 'hybrid', '2026-12-31' ),
			array( 'Support Specialist', 'Help our customers succeed.', 'Support', 'Remote', 'Part Time', '', '', '', 'jobs@example.com', 'remote', '' ),
		);

		return array_map( array( Csv::class, 'escape_row' ), $rows );
	}
}
