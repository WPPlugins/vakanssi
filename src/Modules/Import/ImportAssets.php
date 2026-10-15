<?php
/**
 * Shared browser behaviour for the two importers.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enqueues the asset both import screens need.
 *
 * A plain service: it registers no menu, no admin-post action and no route, so
 * it works whichever import module is switched on. It exists because the helper
 * previously lived on CsvImportPage, and ImportPage calling it was a reference
 * from the "import" module into the "csv_import" module: switch CSV import off
 * and the rival-plugin importer would stop continuing its batches.
 */
final class ImportAssets {

	/**
	 * Script handle for the batch auto-continue behaviour.
	 */
	const AUTO_CONTINUE_HANDLE = 'vakanssi-import-autocontinue';

	/**
	 * Enqueue the batch auto-continue script for one form.
	 *
	 * A real enqueue rather than an inline <script> tag: the wordpress.org
	 * guidelines ask for the enqueue API, and both callers run inside a page
	 * callback, so a footer-registered handle still prints.
	 *
	 * @param string $form_id DOM id of the form to resubmit.
	 * @param int    $delay   Pause before resubmitting, in milliseconds.
	 * @return void
	 */
	public static function enqueue_auto_continue( $form_id, $delay = 300 ) {
		$file = VAKANSSI_PLUGIN_DIR . 'assets/js/import-autocontinue.js';
		if ( ! file_exists( $file ) ) {
			return;
		}

		wp_enqueue_script(
			self::AUTO_CONTINUE_HANDLE,
			VAKANSSI_PLUGIN_URL . 'assets/js/import-autocontinue.js',
			array(),
			(string) filemtime( $file ),
			true
		);

		wp_localize_script(
			self::AUTO_CONTINUE_HANDLE,
			'vakanssiImportAutoContinue',
			array(
				'formId' => (string) $form_id,
				'delay'  => (int) $delay,
			)
		);
	}
}
