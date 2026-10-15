<?php
/**
 * $_FILES entry normalisation.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalises the leaves of a single uploaded file to scalar-safe values.
 *
 * Shared by every upload path (the public apply form, the staff "Add
 * application" screen, and the CSV importer) so the shape every caller hands
 * on to storage is decided in one place. It never reads `$_FILES` itself:
 * each caller reads its own entry's leaves in its request handler, below that
 * handler's nonce check, and passes them here.
 *
 * What that nonce check means differs by caller. `AddApplicationPage::handle()`
 * and `CsvImportPage::handle_upload()` stop on a bad nonce
 * (`check_admin_referer()`). The public apply form,
 * `SubmissionHandler::handle()`, stops on one only for a logged-in applicant;
 * for a logged-out applicant the nonce is advisory (page caches serve stale
 * ones), and the signed time-trap, honeypot, throttles and captcha decide.
 */
class UploadedFile {

	/**
	 * Normalise one file's leaves, as read from `$_FILES[ $key ]` by the caller.
	 *
	 * Callers read `name` through `sanitize_file_name()` and `type` through
	 * `sanitize_text_field()`, each after `wp_unslash()`. `tmp_name` they read
	 * through `sanitize_text_field()` alone: PHP never slashes `$_FILES`, and
	 * `wp_unslash()` would strip the backslashes from a Windows temp path
	 * (`C:\Windows\Temp\php1A2B.tmp`), so the upload would be refused.
	 * `sanitize_text_field()` keeps backslashes, and a temp path holds none of
	 * what it removes (tags, line breaks, percent-encoded octets). The path is
	 * trusted only once `is_uploaded_file()` confirms PHP created that file
	 * for this request
	 * ({@see \Vakanssi\Security\ProtectedStorage::is_genuine_upload()},
	 * {@see \Vakanssi\Modules\Import\CsvImportPage::is_genuine_upload()}),
	 * and `wp_handle_upload()` checks it again before it moves the file.
	 *
	 * A caller passes `name` as null when the entry has no single name: none
	 * was posted, or the field was posted as a list (`vakanssi_cv[]`), where
	 * PHP builds every leaf as an array. Neither is one file.
	 *
	 * @param array<string, mixed> $leaves The entry's `name`, `type`,
	 *                                     `tmp_name`, `error` and `size`.
	 * @return array{name: string, type: string, tmp_name: string, error: int, size: int}|null
	 *         The entry, or null when there is no single file name.
	 */
	public static function normalise( array $leaves ) {
		if ( ! isset( $leaves['name'] ) || ! is_string( $leaves['name'] ) ) {
			return null;
		}

		return array(
			'name'     => $leaves['name'],
			'type'     => isset( $leaves['type'] ) && is_string( $leaves['type'] ) ? $leaves['type'] : '',
			'tmp_name' => isset( $leaves['tmp_name'] ) && is_string( $leaves['tmp_name'] ) ? $leaves['tmp_name'] : '',
			'error'    => isset( $leaves['error'] ) && is_int( $leaves['error'] ) ? $leaves['error'] : UPLOAD_ERR_NO_FILE,
			'size'     => isset( $leaves['size'] ) && is_int( $leaves['size'] ) ? $leaves['size'] : 0,
		);
	}
}
