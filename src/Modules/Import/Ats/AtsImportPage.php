<?php
/**
 * Tools, Import, "From another ATS (CSV)": handlers and screens.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Ats;

use Vakanssi\Admin\Admin;
use Vakanssi\Admin\StorageNotice;
use Vakanssi\Modules\Import\ImportAssets;
use Vakanssi\Modules\Import\Sources\AbstractSource;
use Vakanssi\Modules\Jobs\JobEligibility;
use Vakanssi\Modules\Jobs\JobFields;
use Vakanssi\Modules\Pipeline\StageService;
use Vakanssi\Security\Capabilities;
use Vakanssi\Security\ProtectedStorage;
use Vakanssi\Support\JobTitle;
use Vakanssi\Support\PageCache;
use Vakanssi\Support\UploadedFile;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Upload, map, check, import: four admin-post handlers and the screen that
 * routes between them, hosted inline in Hiring, Tools, Import (see
 * {@see \Vakanssi\Admin\Admin::render_tools_import()}). Every handler needs
 * MANAGE_SETTINGS and its own nonce; so does the report download.
 *
 * The optional zip of CV files goes up before the CSV, in chunks, through
 * two admin-ajax handlers ({@see handle_zip_chunk()}, {@see handle_zip_status()}):
 * admin-ajax rather than admin-post because the browser needs a JSON answer
 * per chunk (the size received, the reason for a refusal) and must stay on
 * the page, where admin-post's handlers answer with a redirect. The CSV
 * form then names the finished zip, and the CSV upload records it next to
 * the CSV.
 *
 * Every handler that reads and then writes the user's import state or its
 * files holds the user's lock ({@see AtsState::lock()}) for its whole run:
 * the upload, the check and the stop/delete action here, each import request
 * inside {@see AtsImporter::run()}. One that finds it held is refused with a
 * message that fits it. The lock is released in {@see redirect()} before the
 * redirect exits (PHP runs no `finally` on exit()), in a `finally` for an
 * exception, and for a fatal error such as a time-out both from WordPress's
 * error page and from a shutdown function (see {@see hold()}).
 */
class AtsImportPage {

	const UPLOAD_ACTION  = 'vakanssi_ats_upload';
	const CHECK_ACTION   = 'vakanssi_ats_check';
	const IMPORT_ACTION  = 'vakanssi_ats_import';
	const REPORT_ACTION  = 'vakanssi_ats_report';
	const CANCEL_ACTION  = 'vakanssi_ats_cancel';
	const CONTINUE_NONCE = 'vakanssi_ats_import_continue';

	/**
	 * The CV zip upload: two admin-ajax actions (one chunk, and where an
	 * upload stands) sharing one nonce, the chunk's upload field, and the
	 * field of the CSV form that names a finished zip.
	 */
	const ZIP_CHUNK_ACTION  = 'vakanssi_ats_zip_chunk';
	const ZIP_STATUS_ACTION = 'vakanssi_ats_zip_status';
	const ZIP_NONCE         = 'vakanssi_ats_zip';
	const ZIP_FIELD         = 'vakanssi_ats_zip_chunk';
	const ZIP_TOKEN_FIELD   = 'vakanssi_ats_zip';

	/**
	 * Script handle of the CV zip upload.
	 */
	const ZIP_SCRIPT = 'vakanssi-ats-zip-upload';

	/**
	 * Upload field name.
	 */
	const FIELD = 'vakanssi_ats_csv';

	/**
	 * Query argument on the upload form's action URL. It survives when PHP
	 * drops an upload over `post_max_size` with its whole body, so
	 * {@see Admin::redirect_oversized_upload()} can send the error to this
	 * card instead of the jobs CSV card on the same screen.
	 */
	const FORM_ARG = 'vakanssi_form';

	/**
	 * Seconds one import request keeps starting batches.
	 */
	const REQUEST_BUDGET = 10;

	/**
	 * Whether this render already printed the stale-check message at the top.
	 *
	 * @var bool
	 */
	private $stale_notice_shown = false;

	/**
	 * The error code of the request being rendered ('' for none), so a screen
	 * does not print the same message a second time.
	 *
	 * @var string
	 */
	private $shown_error = '';

	/**
	 * The user whose lock this request holds, 0 for none.
	 *
	 * @var int
	 */
	private $held = 0;

	/**
	 * Files this request wrote that no saved state names yet: deleted when
	 * the request ends without saving the state that names them.
	 *
	 * @var string[]
	 */
	private $pending = array();

	/**
	 * Hook the handlers.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_' . self::UPLOAD_ACTION, array( $this, 'handle_upload' ) );
		add_action( 'admin_post_' . self::CHECK_ACTION, array( $this, 'handle_check' ) );
		add_action( 'admin_post_' . self::IMPORT_ACTION, array( $this, 'handle_import' ) );
		add_action( 'admin_post_' . self::REPORT_ACTION, array( $this, 'handle_report' ) );
		add_action( 'admin_post_' . self::CANCEL_ACTION, array( $this, 'handle_cancel' ) );
		add_action( 'wp_ajax_' . self::ZIP_CHUNK_ACTION, array( $this, 'handle_zip_chunk' ) );
		add_action( 'wp_ajax_' . self::ZIP_STATUS_ACTION, array( $this, 'handle_zip_status' ) );
	}

	/**
	 * Capability gate for every handler and the screen.
	 *
	 * @return void
	 */
	protected function guard() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to import candidates.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Genuine-upload check (wrapped so tests can answer it).
	 *
	 * @param string $tmp Temp path.
	 * @return bool
	 */
	protected function is_genuine_upload( $tmp ) {
		return is_uploaded_file( $tmp );
	}

	/**
	 * Store an uploaded CSV and go to the column step.
	 *
	 * @return void
	 */
	public function handle_upload() {
		$this->guard();
		check_admin_referer( self::UPLOAD_ACTION );

		// The upload's $_FILES leaves, read below the nonce check.
		$file = UploadedFile::normalise(
			array(
				'name'     => isset( $_FILES[ self::FIELD ]['name'] ) && is_string( $_FILES[ self::FIELD ]['name'] ) ? sanitize_file_name( wp_unslash( $_FILES[ self::FIELD ]['name'] ) ) : null,
				'type'     => isset( $_FILES[ self::FIELD ]['type'] ) ? sanitize_text_field( wp_unslash( $_FILES[ self::FIELD ]['type'] ) ) : '',
				'tmp_name' => isset( $_FILES[ self::FIELD ]['tmp_name'] ) && is_string( $_FILES[ self::FIELD ]['tmp_name'] ) ? sanitize_text_field( $_FILES[ self::FIELD ]['tmp_name'] ) : '',
				'error'    => isset( $_FILES[ self::FIELD ]['error'] ) ? (int) $_FILES[ self::FIELD ]['error'] : UPLOAD_ERR_NO_FILE,
				'size'     => isset( $_FILES[ self::FIELD ]['size'] ) ? (int) $_FILES[ self::FIELD ]['size'] : 0,
			)
		);
		// The finished CV zip the form names ({@see AtsZip::token()}), if any.
		$zip_token = AtsZip::enabled() && isset( $_POST[ self::ZIP_TOKEN_FIELD ] ) ? sanitize_key( wp_unslash( $_POST[ self::ZIP_TOKEN_FIELD ] ) ) : '';
		// Uploading replaces this user's import (its files go), so it must
		// not overlap any step of it: while one runs, the upload is refused
		// before anything is written. Another admin's import does not matter.
		$user_id = get_current_user_id();
		$this->hold( $user_id, 'upload_busy' );
		try {
			// The zip the form names must still be the one uploaded (another
			// tab may have replaced or deleted it): otherwise nothing is kept,
			// rather than an import without the CVs the admin chose.
			$previous = AtsState::get( $user_id, true );
			$zip      = null;
			if ( '' !== $zip_token ) {
				if ( ! hash_equals( AtsZip::token( $previous ), $zip_token ) ) {
					$this->redirect( array( 'ats_error' => 'zip_changed' ) );
				}
				$zip = $previous['zip'];
			}
			$stored = $this->store_upload( $file );
			if ( is_string( $stored ) ) {
				$this->redirect( array( 'ats_error' => $stored ) );
			}
			$this->pending[] = (string) $stored['file'];
			AtsStore::ensure_scheduled();
			$preset = AtsColumnMap::detect_preset( $stored['headers'] );
			$fresh  = $stored + array(
				'phase'   => 'uploaded',
				'created' => time(),
				'preset'  => $preset,
				'map'     => AtsColumnMap::auto_match( $stored['headers'], $preset ),
			);
			if ( null !== $zip ) {
				$fresh['zip'] = $zip;
			}
			$saved = AtsState::save( $user_id, $fresh );
			if ( ! $saved ) {
				$this->redirect( array( 'ats_error' => 'upload_not_saved' ) );
			}
			// The previous import's files go only now that the new state is
			// saved: a save that fails leaves the old state naming them (the
			// kept zip among them) instead of leaving them with no state, for
			// settle() to delete.
			$this->delete_named( $previous, null === $zip ? '' : (string) $zip['file'] );
			$this->pending = array();
			$this->redirect( array() );
		} finally {
			$this->settle();
		}
	}

	/**
	 * Validate an upload and keep it.
	 *
	 * @param array<string, mixed>|null $file Normalised upload.
	 * @return array<string, mixed>|string Stored facts, or an error code.
	 */
	private function store_upload( $file ) {
		if ( ! is_array( $file ) || ! isset( $file['tmp_name'], $file['name'], $file['error'] ) ) {
			return 'no_file';
		}
		if ( in_array( (int) $file['error'], array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
			return 'too_big';
		}
		if ( UPLOAD_ERR_NO_FILE === (int) $file['error'] ) {
			return 'no_file';
		}
		if ( UPLOAD_ERR_OK !== (int) $file['error'] ) {
			return 'upload_failed';
		}
		// A folder that answers web requests would hand the whole file to
		// anyone who guessed its name, for as long as the import takes.
		// ensure() measures the folder again first when the recorded result
		// is stale, so an old "protected" cannot let the file in.
		$storage = new ProtectedStorage();
		$storage->ensure();
		if ( $storage->is_http_exposed() ) {
			return 'storage_exposed';
		}
		$tmp = (string) $file['tmp_name'];
		if ( ! $this->is_genuine_upload( $tmp ) ) {
			return 'not_uploaded';
		}
		if ( 'csv' !== strtolower( (string) pathinfo( sanitize_file_name( (string) $file['name'] ), PATHINFO_EXTENSION ) ) ) {
			return 'not_csv';
		}
		$size = max( (int) $file['size'], (int) filesize( $tmp ) );
		if ( $size <= 0 ) {
			return 'empty';
		}
		if ( $size > AtsStore::max_bytes() ) {
			return 'too_big';
		}

		// Pending from before the first byte: a time-out while the file is
		// converted leaves a partial copy that settle() then removes.
		$store           = new AtsStore();
		$name            = AtsStore::new_name();
		$this->pending[] = $name;
		$stored          = $store->store_upload( $tmp, $name );
		// Measured exposed while the file was being written (another request
		// recorded it): the file goes again, and the upload is refused. Read
		// from the database: this request's cached copy is the one it read
		// before writing.
		AtsState::forget_cached_option( 'vakanssi_' . ProtectedStorage::HTTP_OPTION );
		if ( is_array( $stored ) && $storage->is_http_exposed() ) {
			$store->delete( $stored['file'] );
			return 'storage_exposed';
		}

		return $stored;
	}

	/**
	 * Save the column map and run the check over the whole file.
	 *
	 * @return void
	 */
	public function handle_check() {
		$this->guard();
		check_admin_referer( self::CHECK_ACTION );

		// Each value is one <select>'s choice; clean_map() keeps only known fields.
		$posted  = isset( $_POST['map'] ) && is_array( $_POST['map'] ) ? (array) map_deep( wp_unslash( $_POST['map'] ), 'sanitize_key' ) : null;
		$user_id = get_current_user_id();
		$this->hold( $user_id, 'busy' );
		try {
			// Read once the lock is held, from the database: the page that
			// posted this may be older than another tab's import.
			$state = AtsState::get( $user_id, true );
			$phase = isset( $state['phase'] ) ? (string) $state['phase'] : '';
			if ( ! in_array( $phase, array( 'uploaded', 'checked' ), true ) ) {
				$this->redirect( array( 'ats_error' => '' === $phase ? 'expired' : 'moved_on' ) );
			}

			if ( null !== $posted ) {
				$state['map'] = AtsColumnMap::clean_map( $posted, count( (array) $state['headers'] ) );
			}
			$mapped = array_filter( (array) $state['map'] );
			if ( array() === array_intersect( $mapped, array( 'email', 'name', 'first_name', 'last_name' ) ) ) {
				// Kept so the column step shows the choices again; a check of
				// another map no longer describes this one. Its report is
				// pending from here: settle() removes it once no saved state
				// names it, and keeps it when the reset was not saved (the
				// check stays as it was), whatever stops this step.
				if ( isset( $state['report'] ) && '' !== (string) $state['report'] ) {
					$this->pending[] = (string) $state['report'];
				}
				if ( ! AtsState::save( $user_id, $this->to_column_step( $state ) ) ) {
					$this->redirect( array( 'ats_error' => 'columns_not_saved' ) );
				}
				$this->redirect( array( 'ats_error' => 'no_identity_column' ) );
			}

			$report          = AtsStore::new_name( true );
			$this->pending[] = $report;
			$checked         = ( new AtsImporter() )->check( $state, $report );
			if ( is_string( $checked ) ) {
				$this->redirect( array( 'ats_error' => $checked ) );
			}
			// Old and new report both pending: settle() keeps the one the
			// saved state names (the new one once the save lands, the old one
			// if it did not) and removes the other, however this step ends.
			// No import runs on the old one: the phase was read under the lock.
			$old = isset( $state['report'] ) ? (string) $state['report'] : '';
			if ( '' !== $old && $old !== $report ) {
				$this->pending[] = $old;
			}
			if ( ! AtsState::save( $user_id, $checked ) ) {
				$this->redirect( array( 'ats_error' => 'check_not_saved' ) );
			}
			$this->redirect( array() );
		} finally {
			$this->settle();
		}
	}

	/**
	 * A state put back at the column step: no check summary, no report and
	 * nothing the check step chose. The report's file is the caller's to
	 * delete, once this state is saved.
	 *
	 * @param array<string, mixed> $state State, with the new map.
	 * @return array<string, mixed>
	 */
	private function to_column_step( array $state ) {
		unset( $state['report'], $state['check'], $state['stage_map'], $state['cursor'], $state['totals'], $state['report_fresh'] );
		$state['phase'] = 'uploaded';

		return $state;
	}

	/**
	 * Start or continue the import.
	 *
	 * @return void
	 */
	public function handle_import() {
		$this->guard();
		check_admin_referer( self::IMPORT_ACTION );

		// The check step's choices: stage ids from <select>s (cast to int and
		// matched against the pipeline in apply_choices()), a time zone key
		// and the retention choice (validated in apply_choices()).
		$posted_stages    = isset( $_POST['stage'] ) && is_array( $_POST['stage'] ) ? array_map( 'absint', wp_unslash( $_POST['stage'] ) ) : array();
		$posted_zone      = isset( $_POST['timezone'] ) ? sanitize_key( wp_unslash( $_POST['timezone'] ) ) : 'utc';
		$posted_retention = isset( $_POST['retention'] ) ? sanitize_key( wp_unslash( $_POST['retention'] ) ) : '';
		// The check the posting page was drawn from ({@see check_token()}).
		$posted_check = isset( $_POST['check'] ) ? sanitize_key( wp_unslash( $_POST['check'] ) ) : '';

		// A first look, to answer a request that cannot run without taking
		// the lock; run() reads the state again once it holds it.
		$user_id = get_current_user_id();
		$state   = AtsState::get( $user_id );
		$phase   = isset( $state['phase'] ) ? (string) $state['phase'] : '';
		if ( ! in_array( $phase, array( 'checked', 'importing' ), true ) ) {
			$codes = array(
				''     => 'expired',
				'done' => 'already_done',
			);
			$this->redirect( array( 'ats_error' => isset( $codes[ $phase ] ) ? $codes[ $phase ] : 'moved_on' ) );
		}
		if ( 'checked' === $phase && '' !== (string) $state['check']['error'] ) {
			$this->redirect( array( 'ats_error' => (string) $state['check']['error'] ) );
		}
		$problem = AtsImporter::zip_problem( $state );
		if ( '' !== $problem ) {
			$this->redirect( array( 'ats_error' => $problem ) );
		}
		if ( 'checked' === $phase && AtsImporter::check_is_stale( (array) $state['check'], $state ) ) {
			$this->redirect( array( 'ats_error' => 'check_stale' ) );
		}
		// Retention has no default: the operator must say whether the
		// period counts from the import or from the original dates.
		if ( 'checked' === $phase && ! in_array( $posted_retention, array( 'import', 'original' ), true ) ) {
			$this->redirect( array( 'ats_error' => 'retention_choice' ) );
		}

		// The check step's choices are applied to the state the importer
		// reads once it holds the lock, and only while that state is still
		// at the check step: a request that read the state before another one
		// started the import must not put it back to the start. They are
		// saved before the first batch runs, so a failed first batch shows
		// the check screen with them still made. The stage choices are
		// matched to the check's stage values by position, so they apply only
		// to the check the page showed: after another tab checked again, the
		// page is out of date.
		$page    = $this;
		$prepare = static function ( array $fresh ) use ( $page, $posted_stages, $posted_zone, $posted_retention, $posted_check ) {
			if ( ! in_array( $posted_retention, array( 'import', 'original' ), true ) ) {
				return 'retention_choice';
			}
			// Compared as posted: the field is read through sanitize_key(),
			// so a pluggable wp_hash() with other characters still matches.
			if ( '' === $posted_check || ! hash_equals( sanitize_key( self::check_token( $fresh ) ), $posted_check ) ) {
				return 'moved_on';
			}
			return $page->apply_choices( $fresh, $posted_stages, $posted_zone, $posted_retention );
		};

		// run() takes and releases the user's lock itself, before it returns.
		$result = ( new AtsImporter() )->run( $user_id, self::REQUEST_BUDGET, $prepare );
		if ( '' !== $result['error'] ) {
			$this->redirect( array( 'ats_error' => $result['error'] ) );
		}
		if ( 'done' === $result['state']['phase'] ) {
			$this->redirect( array( 'ats_done' => '1' ) );
		}
		$this->redirect( array( '_wpnonce' => wp_create_nonce( self::CONTINUE_NONCE ) ) );
	}

	/**
	 * What names one check of an import, for the check screen's form to post
	 * back: its report is new on every check. A hash, so the report's file
	 * name stays out of the page.
	 *
	 * @param array<string, mixed> $state State.
	 * @return string '' when the state has no check.
	 */
	public static function check_token( array $state ) {
		if ( empty( $state['report'] ) || ! isset( $state['check'] ) ) {
			return '';
		}

		return wp_hash( 'vakanssi_ats_check|' . (string) $state['report'] );
	}

	/**
	 * The stage per value and the time zone, from the check step's form.
	 *
	 * Only a stage of this site's pipeline is accepted; anything else keeps
	 * the guess shown on the screen.
	 *
	 * @param array<string, mixed>   $state     Checked state.
	 * @param array<int|string, int> $posted    Stage id per stage row, as posted.
	 * @param string                 $zone      Posted time zone key.
	 * @param string                 $retention `import` or `original`.
	 * @return array<string, mixed>
	 */
	public function apply_choices( array $state, array $posted, $zone, $retention ) {
		$valid = array();
		foreach ( ( new StageService() )->for_job( 0 ) as $stage ) {
			$valid[ (int) $stage['id'] ] = true;
		}
		$map = array();
		foreach ( (array) $state['check']['stages'] as $index => $stage ) {
			$chosen = isset( $posted[ $index ] ) ? (int) $posted[ $index ] : 0;
			$map[ AtsStages::fold( (string) $stage['value'] ) ] = isset( $valid[ $chosen ] ) ? $chosen : (int) $stage['guess'];
		}

		$state['stage_map'] = $map;
		$state['timezone']  = 'site' === $zone ? 'site' : 'utc';
		$state['retention'] = 'import' === $retention ? 'import' : 'original';

		return $state;
	}

	/**
	 * Download the report.
	 *
	 * @return void
	 */
	public function handle_report() {
		$this->guard();
		check_admin_referer( self::REPORT_ACTION );
		$this->stream_report( true );
	}

	/**
	 * Send the report file.
	 *
	 * @param bool $end Whether to end the request after.
	 * @return void
	 */
	public function stream_report( $end = true ) {
		$state = AtsState::get( get_current_user_id() );
		$path  = ( new AtsStore() )->path( isset( $state['report'] ) ? $state['report'] : '' );
		if ( false === $path ) {
			wp_die( esc_html__( 'There is no report to download. It is deleted with the uploaded file.', 'vakanssi' ), '', array( 'response' => 404 ) );
		}

		nocache_headers();
		PageCache::bypass();
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="vakanssi-import-report.csv"' );
			header( 'X-Content-Type-Options: nosniff' );
		}
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams a private report from protected storage after the nonce and capability checks.
		if ( $end ) {
			exit;
		}
	}

	/**
	 * Delete the uploaded files and the state.
	 *
	 * @return void
	 */
	public function handle_cancel() {
		$this->guard();
		check_admin_referer( self::CANCEL_ACTION );
		$user_id = get_current_user_id();
		$this->hold( $user_id, 'busy_delete' );
		try {
			// What the notice after the redirect may say depends on what is
			// being deleted, so it is read first.
			$state   = AtsState::get( $user_id, true );
			$phase   = isset( $state['phase'] ) ? (string) $state['phase'] : '';
			$has_zip = ! empty( $state['zip']['file'] ) || ! empty( $state['zip_part']['file'] );
			$what    = '';
			if ( in_array( $phase, array( 'importing', 'done' ), true ) ) {
				$what = 'import';
			} elseif ( '' !== $phase ) {
				$what = 'nothing';
			} elseif ( $has_zip ) {
				$what = 'cv';
			}
			// Nothing stored (a second click, another tab already cancelled):
			// no "deleted" notice, since this request deleted nothing.
			$args = array();
			if ( '' !== $what ) {
				$args = array(
					'ats_deleted' => '1',
					'ats_what'    => $what,
				);
				if ( $has_zip ) {
					$args['ats_zip'] = '1';
				}
			}
			$this->discard( $user_id );
			$this->redirect( $args );
		} finally {
			$this->settle();
		}
	}

	/**
	 * Receive one chunk of the CV zip (admin-ajax).
	 *
	 * POST: `offset` (where the chunk starts), `total` (the zip's size),
	 * `client` (what the browser says about its file: name, size, last
	 * change; only a hash of it is kept), and the chunk in {@see ZIP_FIELD}.
	 * The chunk is appended only to this user's own upload, named in this
	 * user's state, and only at its current end: any other offset is refused
	 * with the size received, so the browser resumes from there. An offset of
	 * 0 for another file starts a new upload, which replaces an unfinished
	 * one; a later chunk of the replaced file is refused, so two tabs cannot
	 * keep replacing each other. The size cap, the free disk space and the
	 * storage folder are checked before anything is written. When the last
	 * byte arrives the zip is checked ({@see AtsZip::verify()}) and recorded
	 * as the user's zip, replacing the previous one; a broken one is deleted.
	 * A whole upload whose finishing request died before it recorded the
	 * zip is finished by the next chunk of the same file, and a file already
	 * recorded is answered as finished (a retry whose answer was lost, a
	 * second tab), so neither is ever stuck or told it was deleted.
	 *
	 * The whole request holds the user's lock ({@see take()}): it reads the
	 * state, writes the file and saves the state, so a second tab's chunk or
	 * a "Cancel import" waits for none of it and is refused instead.
	 *
	 * @return void
	 */
	public function handle_zip_chunk() {
		$this->zip_gate();
		check_ajax_referer( self::ZIP_NONCE );
		if ( ! AtsZip::enabled() ) {
			$this->zip_refuse( 'zip_off' );
		}

		$offset = isset( $_POST['offset'] ) ? absint( wp_unslash( $_POST['offset'] ) ) : -1;
		$total  = isset( $_POST['total'] ) ? absint( wp_unslash( $_POST['total'] ) ) : 0;
		$client = isset( $_POST['client'] ) ? sanitize_text_field( wp_unslash( $_POST['client'] ) ) : '';
		// The chunk's $_FILES leaves, read below the nonce check.
		$error  = isset( $_FILES[ self::ZIP_FIELD ]['error'] ) ? (int) $_FILES[ self::ZIP_FIELD ]['error'] : UPLOAD_ERR_NO_FILE;
		$tmp    = isset( $_FILES[ self::ZIP_FIELD ]['tmp_name'] ) && is_string( $_FILES[ self::ZIP_FIELD ]['tmp_name'] ) ? sanitize_text_field( $_FILES[ self::ZIP_FIELD ]['tmp_name'] ) : '';
		$length = UPLOAD_ERR_OK === $error && '' !== $tmp && $this->is_genuine_upload( $tmp ) ? (int) filesize( $tmp ) : -1;

		if ( ! AtsZip::supported() ) {
			$this->zip_refuse( 'zip_unsupported' );
		}
		if ( '' === $client || $total <= 0 || $length <= 0 || $offset < 0 || $length > AtsZip::chunk_bytes() || $offset + $length > $total ) {
			$this->zip_refuse( 'bad_chunk' );
		}
		if ( $total > AtsZip::max_bytes() ) {
			$this->zip_refuse( 'zip_too_big' );
		}

		$user_id = get_current_user_id();
		if ( ! $this->take( $user_id ) ) {
			$this->zip_refuse( 'zip_busy' );
		}
		try {
			$this->receive_chunk( $user_id, $offset, $total, AtsZip::fingerprint( $client ), $tmp, $length );
		} finally {
			$this->settle();
		}
	}

	/**
	 * The part of {@see handle_zip_chunk()} that runs under the user's lock.
	 * Every way out answers the browser, which ends the request.
	 *
	 * @param int    $user_id User.
	 * @param int    $offset  Where the chunk starts.
	 * @param int    $total   Declared size of the zip.
	 * @param string $client  Fingerprint of the browser's file.
	 * @param string $tmp     The chunk PHP received.
	 * @param int    $length  Its size.
	 * @return void
	 */
	private function receive_chunk( $user_id, $offset, $total, $client, $tmp, $length ) {
		$store = new AtsStore();
		$state = AtsState::get( $user_id, true );

		// The zip goes up before the CSV. Once the CSV is in, the import has
		// moved on: a page from before that cannot add a zip to it.
		if ( ! empty( $state['phase'] ) && false !== $store->path( isset( $state['file'] ) ? $state['file'] : '' ) ) {
			$this->zip_refuse( 'zip_moved_on' );
		}

		// A folder that answers web requests would hand the zip to anyone
		// who guessed its name. Measured again when the recorded result is
		// stale; an unfinished upload goes.
		$storage = new ProtectedStorage();
		// The zip is written in place (r+b, fseek, ftruncate) and opened by
		// libzip from a local path, which a stream wrapper (a media-offload
		// plugin's) cannot give. ProtectedStorage accepts such a folder for
		// other callers, so this import refuses it before the first chunk.
		if ( wp_is_stream( (string) $storage->base_dir() ) ) {
			$this->zip_refuse( 'zip_local_storage' );
		}
		$storage->ensure();
		if ( $storage->is_http_exposed() ) {
			$this->drop_part( $user_id, $state );
			$this->zip_refuse( 'storage_exposed' );
		}

		$part = isset( $state['zip_part'] ) && is_array( $state['zip_part'] ) ? $state['zip_part'] : null;
		$path = null === $part ? false : $store->path( isset( $part['file'] ) ? $part['file'] : '' );
		$same = null !== $part && false !== $path && hash_equals( (string) $part['client'], $client ) && (int) $part['total'] === $total;

		// This file is already uploaded and checked: a retry of its last
		// chunk whose answer was lost, or a second tab sending the same
		// file. It gets the same answer the finishing request got.
		if ( ! $same && self::finished_zip( $state, $client, $total ) ) {
			$this->zip_answer(
				array(
					'received' => $total,
					'total'    => $total,
					'complete' => true,
					'token'    => AtsZip::token( $state ),
				)
			);
		}

		if ( $same ) {
			clearstatcache( true, $path );
			if ( (int) filesize( $path ) === $total ) {
				// The whole file arrived, but the request that brought the last
				// byte died before it checked and recorded it (a time-out, a
				// fatal error in the check, a failed save). Any chunk of the
				// same file finishes it now; nothing more is written.
				$this->finish_zip( $user_id, $state, $path );
			}
		}

		if ( ! $same && 0 === $offset ) {
			// A new upload. Room for it is checked before its first byte.
			if ( ! AtsZip::has_room( $storage->base_dir(), $total, 0 ) ) {
				$this->zip_refuse( 'disk_full' );
			}
			$name            = AtsStore::new_zip_name();
			$this->pending[] = $name;
			$path            = $store->new_path( $name );
			if ( false === $path || ! AtsZip::create( $path ) ) {
				$this->zip_refuse( 'storage' );
			}
			if ( null !== $part && isset( $part['file'] ) ) {
				// The unfinished upload it replaces.
				$this->pending[] = (string) $part['file'];
			}
			$state['zip_part'] = array(
				'file'    => $name,
				'total'   => $total,
				'client'  => $client,
				'started' => time(),
			);
			if ( ! AtsState::save( $user_id, $state ) ) {
				$this->zip_refuse( 'zip_not_saved' );
			}
		} elseif ( null === $part || false === $path ) {
			// Deleted (cancelled, cleaned up, erased): starting over is the
			// admin's call, not this tab's.
			$this->zip_refuse( 'zip_gone' );
		} elseif ( ! $same ) {
			$this->zip_refuse( 'zip_replaced' );
		}

		clearstatcache( true, $path );
		$received = (int) filesize( $path );
		if ( $offset !== $received ) {
			$this->zip_refuse( 'offset', array( 'received' => $received ) );
		}
		if ( $offset > 0 && ! AtsZip::has_room( $storage->base_dir(), $total, $received ) ) {
			$this->zip_refuse( 'disk_full', array( 'received' => $received ) );
		}
		if ( ! AtsZip::append( $path, $tmp, $offset, $length ) ) {
			$this->zip_refuse( 'storage', array( 'received' => $offset ) );
		}
		$received = $offset + $length;

		if ( $received < $total ) {
			// Saved for its time stamp: an upload that keeps going is not
			// one the daily clean-up may take for abandoned.
			AtsState::save( $user_id, $state );
			$this->zip_answer(
				array(
					'received' => $received,
					'total'    => $total,
					'complete' => false,
				)
			);
		}

		$this->finish_zip( $user_id, $state, $path );
	}

	/**
	 * The last chunk arrived: check the zip and record it, or delete it.
	 *
	 * @param int                  $user_id User.
	 * @param array<string, mixed> $state   State naming the upload in `zip_part`.
	 * @param string               $path    Its path.
	 * @return void
	 */
	private function finish_zip( $user_id, array $state, $path ) {
		$part            = $state['zip_part'];
		$this->pending[] = (string) $part['file'];
		$checked         = AtsZip::verify( $path );
		// Read from the database: another request may have measured the
		// folder exposed while this one wrote.
		AtsState::forget_cached_option( 'vakanssi_' . ProtectedStorage::HTTP_OPTION );
		if ( is_array( $checked ) && ( new ProtectedStorage() )->is_http_exposed() ) {
			$checked = 'storage_exposed';
		}
		unset( $state['zip_part'] );
		if ( is_string( $checked ) ) {
			// The file goes with settle(): no saved state names it.
			self::save_or_forget( $user_id, $state );
			$this->zip_refuse( $checked );
		}

		if ( ! empty( $state['zip']['file'] ) ) {
			// The previous zip: replaced, the same rule the CSV follows.
			$this->pending[] = (string) $state['zip']['file'];
		}
		$state['zip'] = array(
			'file'    => (string) $part['file'],
			'bytes'   => (int) $part['total'],
			'entries' => (int) $checked['entries'],
			'client'  => (string) $part['client'],
		);
		if ( ! AtsState::save( $user_id, $state ) ) {
			$this->zip_refuse( 'zip_not_saved' );
		}
		$this->zip_answer(
			array(
				'received' => (int) $part['total'],
				'total'    => (int) $part['total'],
				'complete' => true,
				'token'    => AtsZip::token( $state ),
			)
		);
	}

	/**
	 * Whether a state's finished zip is this browser's file.
	 *
	 * @param array<string, mixed> $state  State.
	 * @param string               $client Fingerprint of the browser's file.
	 * @param int                  $total  Its size.
	 * @return bool
	 */
	private static function finished_zip( array $state, $client, $total ) {
		$zip = isset( $state['zip'] ) && is_array( $state['zip'] ) ? $state['zip'] : null;

		return null !== $zip && isset( $zip['file'], $zip['client'], $zip['bytes'] )
			&& hash_equals( (string) $zip['client'], (string) $client )
			&& (int) $zip['bytes'] === (int) $total
			&& false !== ( new AtsStore() )->path( $zip['file'] );
	}

	/**
	 * Delete an unfinished zip upload and forget it. The caller holds the
	 * user's lock.
	 *
	 * @param int                  $user_id User.
	 * @param array<string, mixed> $state   State.
	 * @return void
	 */
	private function drop_part( $user_id, array $state ) {
		if ( ! isset( $state['zip_part'] ) ) {
			return;
		}
		if ( isset( $state['zip_part']['file'] ) ) {
			$this->pending[] = (string) $state['zip_part']['file'];
		}
		unset( $state['zip_part'] );
		self::save_or_forget( $user_id, $state );
	}

	/**
	 * Save a state, or delete it when nothing is left in it (a state that
	 * held only an upload of CV files that is gone now).
	 *
	 * @param int                  $user_id User.
	 * @param array<string, mixed> $state   State.
	 * @return void
	 */
	private static function save_or_forget( $user_id, array $state ) {
		if ( ! isset( $state['phase'] ) && ! isset( $state['zip'] ) && ! isset( $state['zip_part'] ) ) {
			AtsState::delete( $user_id );
			return;
		}
		AtsState::save( $user_id, $state );
	}

	/**
	 * Where this user's zip upload stands, for a page that was reloaded
	 * (admin-ajax). POST `total` and `client` as for a chunk. Reads only, so
	 * it takes no lock: a chunk that lands meanwhile is corrected by the
	 * offset check.
	 *
	 * @return void
	 */
	public function handle_zip_status() {
		$this->zip_gate();
		check_ajax_referer( self::ZIP_NONCE );
		if ( ! AtsZip::enabled() ) {
			$this->zip_refuse( 'zip_off' );
		}

		$total  = isset( $_POST['total'] ) ? absint( wp_unslash( $_POST['total'] ) ) : 0;
		$client = AtsZip::fingerprint( isset( $_POST['client'] ) ? sanitize_text_field( wp_unslash( $_POST['client'] ) ) : '' );
		$state  = AtsState::get( get_current_user_id(), true );
		$store  = new AtsStore();
		$answer = array(
			'received'    => 0,
			'total'       => $total,
			'complete'    => false,
			'finishing'   => false,
			'chunk_bytes' => AtsZip::chunk_bytes(),
		);

		if ( self::finished_zip( $state, $client, $total ) ) {
			$answer['received'] = $total;
			$answer['complete'] = true;
			$answer['token']    = AtsZip::token( $state );
		}
		$part = isset( $state['zip_part'] ) && is_array( $state['zip_part'] ) ? $state['zip_part'] : null;
		$path = null === $part ? false : $store->path( isset( $part['file'] ) ? $part['file'] : '' );
		if ( ! $answer['complete'] && false !== $path && hash_equals( (string) $part['client'], $client ) && (int) $part['total'] === $total ) {
			clearstatcache( true, $path );
			$answer['received'] = (int) filesize( $path );
			// Every byte is here but it was never checked: the browser sends
			// one chunk (its last byte) and that request finishes it.
			$answer['finishing'] = $answer['received'] === $total;
		}

		$this->zip_answer( $answer );
	}

	/**
	 * Capability gate of both zip handlers, answered as JSON. Each handler
	 * checks its nonce right after, with check_ajax_referer(): a nonce that
	 * fails gets WordPress's own Ajax answer (`-1`, HTTP 403), which the
	 * browser reads as an expired session.
	 *
	 * @return void
	 */
	private function zip_gate() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			$this->zip_refuse( 'forbidden', array(), 403 );
		}
	}

	/**
	 * Answer a zip request with success, after ending this request's hold
	 * (the answer exits, and PHP runs no `finally` on exit()).
	 *
	 * @param array<string, mixed> $data Reply.
	 * @return void
	 */
	private function zip_answer( array $data ) {
		$this->settle();
		wp_send_json_success( $data );
	}

	/**
	 * Refuse a zip request with a code, a sentence for the admin, and any
	 * extra fields, after ending this request's hold.
	 *
	 * @param string               $code   Code.
	 * @param array<string, mixed> $extra  Extra fields (`received`).
	 * @param int                  $status HTTP status.
	 * @return void
	 */
	private function zip_refuse( $code, array $extra = array(), $status = 409 ) {
		$this->settle();
		wp_send_json_error(
			array(
				'code'    => (string) $code,
				'message' => 'offset' === $code ? '' : $this->error_message( $code ),
			) + $extra,
			$status
		);
	}

	/**
	 * Delete a user's files and state. The caller holds the user's lock.
	 *
	 * @param int    $user_id User.
	 * @param string $keep    A stored name to leave in place ('' for none).
	 * @return void
	 */
	private function discard( $user_id, $keep = '' ) {
		$this->delete_named( AtsState::get( $user_id, true ), $keep );
		AtsState::delete( $user_id );
	}

	/**
	 * Delete the files a state names.
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $keep  A stored name to leave in place ('' for none).
	 * @return void
	 */
	private function delete_named( array $state, $keep = '' ) {
		$store = new AtsStore();
		foreach ( AtsState::named_files( $state ) as $name ) {
			if ( $name !== $keep ) {
				$store->delete( $name );
			}
		}
	}

	/**
	 * Take the user's lock for this request, or refuse the request.
	 *
	 * Refused, nothing is released: the lock is the other request's.
	 *
	 * @param int    $user_id User.
	 * @param string $refusal Error code to redirect with when it is held.
	 * @return void
	 */
	private function hold( $user_id, $refusal ) {
		if ( ! $this->take( $user_id ) ) {
			$this->redirect( array( 'ats_error' => $refusal ) );
		}
	}

	/**
	 * Take the user's lock for this request, and make sure the hold ends
	 * however the request does ({@see hold()}).
	 *
	 * @param int $user_id User.
	 * @return bool Whether this request now holds it.
	 */
	private function take( $user_id ) {
		if ( ! AtsState::lock( $user_id ) ) {
			return false;
		}
		$this->held = (int) $user_id;
		// A fatal error (a time-out in a long check, running out of memory)
		// skips both the redirect and `finally`. WordPress's own fatal-error
		// handler runs first among the shutdown functions, and a wp_die()
		// handler that exits there (a custom one; the default returns) stops
		// every shutdown function after it, so the hold also ends from the
		// filter that handler applies just before wp_die(). The shutdown
		// function covers sites without that handler
		// (WP_DISABLE_FATAL_ERROR_HANDLER) and a php-error.php drop-in, which
		// replaces the page without applying the filter; a drop-in that
		// exits leaves the lock to go stale. Neither path runs when an
		// active recovery-mode session redirects and exits before the page
		// (class-wp-recovery-mode.php, redirect_protected()) or a
		// fatal-error-handler.php drop-in handler exits: then the lock goes
		// stale after ImportLock::STALE_AFTER and the step's partial file
		// waits for the daily clean-up. A drop-in handler that returns
		// leaves the shutdown function to run.
		//
		// Takeover caveat: ImportLock::release() deletes the lock whoever
		// holds it now. A step that ran past ImportLock::STALE_AFTER, so that
		// another step took the lock over, deletes that step's lock when it
		// ends (here or on any other way out), and a third step can then
		// start beside the second. Left as is: release() is shared with the
		// other importers, and a step that long has already overlapped one.
		add_filter( 'wp_php_error_args', array( $this, 'settle_on_fatal_error' ) );
		register_shutdown_function( array( $this, 'settle' ) );

		return true;
	}

	/**
	 * Hooked to `wp_php_error_args` while this request holds the lock: end
	 * the hold on WordPress's fatal-error page, before its wp_die().
	 *
	 * @param array<string, mixed> $args wp_die() arguments.
	 * @return array<string, mixed> The same arguments.
	 */
	public function settle_on_fatal_error( $args ) {
		$this->settle();

		return $args;
	}

	/**
	 * End this request's hold: delete the files it wrote that no saved state
	 * names, then release the lock. Safe to call more than once.
	 *
	 * @return void
	 */
	public function settle() {
		remove_filter( 'wp_php_error_args', array( $this, 'settle_on_fatal_error' ) );
		if ( array() !== $this->pending ) {
			// A pending file the stored state names (read from the database)
			// is kept: the step's save landed, whatever stopped it after that
			// (a fatal error, an exception in another plugin's option hook).
			$user  = $this->held > 0 ? $this->held : get_current_user_id();
			$named = AtsState::named_files( AtsState::get( $user, true ) );
			$store = new AtsStore();
			foreach ( $this->pending as $name ) {
				if ( ! in_array( (string) $name, $named, true ) ) {
					$store->delete( $name );
				}
			}
			$this->pending = array();
		}
		if ( $this->held > 0 ) {
			AtsState::unlock( $this->held );
			$this->held = 0;
		}
	}

	/**
	 * Redirect back to this section, after ending this request's hold:
	 * the redirect exits, and PHP runs no `finally` on exit().
	 *
	 * @param array<string, string> $args Query args.
	 * @return void
	 */
	private function redirect( array $args ) {
		$this->settle();
		wp_safe_redirect(
			add_query_arg(
				array_merge(
					array(
						'page' => Admin::MENU_SLUG . '-tools',
						'tab'  => 'import',
					),
					$args
				),
				admin_url( 'admin.php' )
			) . '#card-import-ats'
		);
		exit;
	}

	/*
	---------------------------------------------------------------------
	 * Screens
	 * ------------------------------------------------------------------- */

	/**
	 * Render the section body (the Tools screen supplies the card).
	 *
	 * @return void
	 */
	public function render_body() {
		$this->guard();

		// The redirect after a batch that left rows to import carries a
		// CONTINUE_NONCE. Only a request with a valid one auto-submits the next
		// batch; without it the page waits for a click, so a link sent to an
		// admin cannot run an import batch in their browser.
		$continue_nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$continue_ok    = wp_verify_nonce( $continue_nonce, self::CONTINUE_NONCE );

		// Display state either way: a fixed message per code; the handlers
		// verify their own nonces.
		$error             = isset( $_GET['ats_error'] ) ? sanitize_key( wp_unslash( $_GET['ats_error'] ) ) : '';
		$this->shown_error = $error;
		if ( '' !== $error && 'storage_exposed' !== $error ) {
			// A refused stale import lands back on the stale check screen, which
			// must not print the same message a second time.
			$this->stale_notice_shown = ( 'check_stale' === $error );
			echo '<div class="notice notice-error inline"><p>' . esc_html( $this->error_message( $error ) ) . '</p></div>';
		}
		if ( isset( $_GET['ats_deleted'] ) ) {
			$what = isset( $_GET['ats_what'] ) ? sanitize_key( wp_unslash( $_GET['ats_what'] ) ) : '';
			echo '<div class="notice notice-success inline"><p>' . esc_html( $this->deleted_message( $what, isset( $_GET['ats_zip'] ) ) ) . '</p></div>';
		}
		$this->render_storage_state( 'storage_exposed' === $error );

		$state = AtsState::get( get_current_user_id() );
		$phase = isset( $state['phase'] ) ? (string) $state['phase'] : '';
		if ( '' !== $phase && false === ( new AtsStore() )->path( isset( $state['file'] ) ? $state['file'] : '' ) && 'done' !== $phase ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The uploaded file is no longer there. Please upload it again.', 'vakanssi' ) . '</p></div>';
			$phase = '';
		}

		if ( AtsZip::erased( $state ) && in_array( $phase, array( 'uploaded', 'checked', 'importing' ), true ) && 'zip_erased' !== $error ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $this->error_message( 'zip_erased' ) ) . '</p></div>';
		}

		switch ( $phase ) {
			case 'uploaded':
				$this->render_map( $state );
				break;
			case 'checked':
				$this->render_check( $state );
				break;
			case 'importing':
				$this->render_progress( $state, (bool) $continue_ok );
				break;
			case 'done':
				$this->render_done( $state );
				break;
			default:
				$this->render_upload();
				$this->render_stored_zip_cancel( $state );
		}
	}

	/**
	 * The sentence after a delete: what went, and whether anything was
	 * imported (only a running or finished import left something behind).
	 *
	 * @param string $what 'import' (an import had started), 'nothing' (the
	 *                     file was uploaded, nothing imported), 'cv' (only CV
	 *                     files), or '' for an older link.
	 * @param bool   $zip  Whether CV files were deleted with it.
	 * @return string
	 */
	private function deleted_message( $what, $zip ) {
		if ( 'import' === $what ) {
			return $zip
				? __( 'The uploaded file, its report and the uploaded CV zip were deleted. Candidates and applications already imported stay, with the CVs attached to them.', 'vakanssi' )
				: __( 'The uploaded file and its report were deleted. Any candidates and applications already imported stay.', 'vakanssi' );
		}
		if ( 'nothing' === $what ) {
			return $zip
				? __( 'The uploaded file and the CV files were deleted. Nothing was imported.', 'vakanssi' )
				: __( 'The uploaded file was deleted. Nothing was imported.', 'vakanssi' );
		}
		if ( 'cv' === $what ) {
			return __( 'The uploaded CV files were deleted.', 'vakanssi' );
		}

		return __( 'The uploaded files were deleted.', 'vakanssi' );
	}

	/**
	 * A way to delete CV files that sit on the server with no import to
	 * cancel: a stopped upload, or a finished zip still waiting for its CSV.
	 * They are candidates' personal data, so they do not wait for the next
	 * upload or the 7-day clean-up. It is the cancel form, so it has the
	 * same nonce and capability as the other cancel buttons.
	 *
	 * @param array<string, mixed> $state State.
	 * @return void
	 */
	private function render_stored_zip_cancel( array $state ) {
		$store = new AtsStore();
		$names = array(
			isset( $state['zip']['file'] ) ? $state['zip']['file'] : '',
			isset( $state['zip_part']['file'] ) ? $state['zip_part']['file'] : '',
		);
		foreach ( $names as $name ) {
			if ( '' !== $name && false !== $store->path( $name ) ) {
				$this->render_cancel(
					__( 'Delete the uploaded CV files', 'vakanssi' ),
					'',
					__( 'The zip is removed from the server.', 'vakanssi' )
				);
				return;
			}
		}
	}

	/**
	 * Whether the storage folder is protected, as the card needs it: no
	 * uploads while it answers web requests (and, after one was tried, that
	 * it was refused), a warning while that is not confirmed either way.
	 * Same link as the storage notice.
	 *
	 * @param bool $refused Whether an upload was just refused for it.
	 * @return void
	 */
	private function render_storage_state( $refused ) {
		$storage = new ProtectedStorage();
		if ( ! $storage->has_valid_location() || $storage->is_http_verified() ) {
			return;
		}
		$exposed = $refused || $storage->is_http_exposed();
		echo '<div class="notice ' . ( $exposed ? 'notice-error' : 'notice-warning' ) . ' inline"><p>';
		if ( $refused ) {
			echo esc_html( $this->error_message( 'storage_exposed' ) );
		} elseif ( $exposed ) {
			// Nothing was refused yet: the card says why there is no form.
			esc_html_e( 'Uploads are off while the private storage folder answers direct web requests: anyone who guessed a file\'s name could download your candidates\' details.', 'vakanssi' );
		} else {
			esc_html_e( 'Vakanssi could not confirm that the private storage folder is blocked from direct download. The uploaded file stays there until you delete it or the import\'s clean-up does.', 'vakanssi' );
		}
		echo ' <a href="' . esc_url( StorageNotice::status_url() ) . '">' . esc_html__( 'Protect candidate files', 'vakanssi' ) . '</a></p></div>';
	}

	/**
	 * The upload form.
	 *
	 * @return void
	 */
	private function render_upload() {
		if ( ( new ProtectedStorage() )->is_http_exposed() ) {
			return;
		}
		?>
		<p><?php esc_html_e( 'Upload the candidates CSV exported from your old applicant tracking system. A Workable export is recognised by its columns; for other systems you choose what each column holds.', 'vakanssi' ); ?></p>
		<form id="vakanssi-ats-upload-form" method="post" enctype="multipart/form-data" action="<?php echo esc_url( add_query_arg( self::FORM_ARG, 'ats', admin_url( 'admin-post.php' ) ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::UPLOAD_ACTION ); ?>" />
			<?php wp_nonce_field( self::UPLOAD_ACTION ); ?>
			<p>
				<label for="vakanssi-ats-csv"><?php esc_html_e( 'Candidates CSV', 'vakanssi' ); ?></label><br />
				<input type="file" id="vakanssi-ats-csv" name="<?php echo esc_attr( self::FIELD ); ?>" accept=".csv,text/csv" required />
			</p>
			<p class="description">
				<?php
				/* translators: %s: size limit, e.g. "50 MB". */
				echo esc_html( sprintf( __( 'Up to %s. Nothing is imported until you have checked the file on the next steps.', 'vakanssi' ), size_format( AtsStore::effective_limit() ) ) );
				?>
			</p>
			<?php $this->render_zip_field(); ?>
			<?php submit_button( __( 'Upload', 'vakanssi' ), 'secondary' ); ?>
		</form>
		<?php
	}

	/**
	 * The optional CV zip picker of the upload step. It works only with
	 * JavaScript (the zip goes up in chunks before the form is sent), so it
	 * is hidden until the script shows it, and nothing in it has a name: a
	 * browser without the script never sends the zip, or a token naming one,
	 * with the form.
	 *
	 * A zip already uploaded for this step is offered with a checkbox whose
	 * value is its token; the script gives the box its name when it shows
	 * the field, so the form keeps that zip only when the admin could see
	 * the box (review r1: a hidden, checked, named box kept a zip without
	 * JavaScript). An unfinished upload says how to continue it.
	 *
	 * @return void
	 */
	private function render_zip_field() {
		if ( ! AtsZip::enabled() ) {
			return;
		}
		if ( ! AtsZip::supported() ) {
			echo '<p class="description">' . esc_html__( 'CV files cannot be uploaded: this server cannot open zip files (the PHP zip extension is missing). Ask your host to turn it on, or import the candidates without their CVs.', 'vakanssi' ) . '</p>';
			return;
		}
		// The same refusal the first chunk gives: the zip is written in place
		// and opened by libzip, so the folder must be on this server's disk.
		if ( wp_is_stream( (string) ( new ProtectedStorage() )->base_dir() ) ) {
			echo '<p class="description">' . esc_html( $this->error_message( 'zip_local_storage' ) ) . '</p>';
			return;
		}
		$state = AtsState::get( get_current_user_id() );
		$store = new AtsStore();
		$token = AtsZip::token( $state );
		if ( '' !== $token && false === $store->path( $state['zip']['file'] ) ) {
			$token = '';
		}
		$part     = isset( $state['zip_part'] ) && is_array( $state['zip_part'] ) ? $state['zip_part'] : null;
		$part_at  = null === $part ? false : $store->path( isset( $part['file'] ) ? $part['file'] : '' );
		$disk     = AtsZip::disk_free( ( new ProtectedStorage() )->base_dir() );
		$max      = size_format( AtsZip::max_bytes() );
		$script   = VAKANSSI_PLUGIN_DIR . 'assets/js/ats-zip-upload.js';
		$received = false === $part_at ? 0 : (int) filesize( $part_at );
		?>
		<div id="vakanssi-ats-zip-field" class="vakanssi-ats-zip" hidden>
			<?php if ( '' !== $token ) : ?>
				<p>
					<label>
						<input type="checkbox" id="vakanssi-ats-zip-kept" value="<?php echo esc_attr( $token ); ?>" checked="checked" />
						<?php
						/* translators: %s: size of the zip, e.g. "1.2 GB". */
						echo esc_html( sprintf( __( 'Use the CV files already uploaded (%s)', 'vakanssi' ), size_format( (int) $state['zip']['bytes'] ) ) );
						?>
					</label>
				</p>
			<?php endif; ?>
			<p>
				<label for="vakanssi-ats-zip"><?php echo esc_html( '' !== $token ? __( 'Or choose other CV files (zip)', 'vakanssi' ) : __( 'CV files (zip, optional)', 'vakanssi' ) ); ?></label><br />
				<input type="file" id="vakanssi-ats-zip" accept=".zip,application/zip" aria-describedby="vakanssi-ats-zip-help<?php echo false !== $part_at && $received > 0 ? ' vakanssi-ats-zip-stopped' : ''; ?>" />
			</p>
			<p class="description" id="vakanssi-ats-zip-help">
				<?php
				/* translators: %s: size limit, e.g. "4 GB". */
				echo esc_html( sprintf( __( 'The zip of CV files from your export, up to %s. It goes up in small pieces before the CSV; if the connection drops, choose the same file again to continue where it stopped.', 'vakanssi' ), $max ) );
				?>
			</p>
			<?php if ( false !== $part_at && $received > 0 ) : ?>
				<p class="description" id="vakanssi-ats-zip-stopped">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: bytes received so far, e.g. "1.2 GB", 2: size of the zip, e.g. "4 GB". */
							__( 'An upload of CV files stopped at %1$s of %2$s. To continue where it stopped, choose the same zip file again.', 'vakanssi' ),
							size_format( $received ),
							size_format( (int) $part['total'] )
						)
					);
					?>
				</p>
			<?php endif; ?>
			<?php if ( null === $disk ) : ?>
				<p class="description"><?php esc_html_e( 'The free disk space on the server could not be measured. Make sure it has room for twice the size of the zip.', 'vakanssi' ); ?></p>
			<?php endif; ?>
			<div class="vakanssi-ats-zip-progress" hidden>
				<progress id="vakanssi-ats-zip-bar" max="100" value="0" aria-label="<?php esc_attr_e( 'Upload progress of the CV files', 'vakanssi' ); ?>"></progress>
			</div>
			<p id="vakanssi-ats-zip-status" class="vakanssi-ats-zip-status" aria-live="polite"></p>
			<div id="vakanssi-ats-zip-error" class="notice notice-error inline" role="alert" hidden><p></p></div>
			<input type="hidden" id="vakanssi-ats-zip-token" value="" />
		</div>
		<?php
		if ( ! file_exists( $script ) ) {
			return;
		}
		wp_enqueue_script( self::ZIP_SCRIPT, VAKANSSI_PLUGIN_URL . 'assets/js/ats-zip-upload.js', array(), (string) filemtime( $script ), true );
		wp_localize_script(
			self::ZIP_SCRIPT,
			'vakanssiAtsZip',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( self::ZIP_NONCE ),
				'chunkAction'  => self::ZIP_CHUNK_ACTION,
				'statusAction' => self::ZIP_STATUS_ACTION,
				'tokenField'   => self::ZIP_TOKEN_FIELD,
				'chunkBytes'   => AtsZip::chunk_bytes(),
				'maxBytes'     => AtsZip::max_bytes(),
				'retryDelay'   => 1000,
				/* translators: %s: percentage done, e.g. "45%". */
				'progress'     => __( 'Uploading the CV files: %s', 'vakanssi' ),
				'checking'     => __( 'Sending the last part and checking the CV files. This can take a minute for a large zip.', 'vakanssi' ),
				'done'         => __( 'CV files uploaded. Sending the CSV now.', 'vakanssi' ),
				'empty'        => __( 'That zip file is empty. Choose the zip of CV files from your export, or leave the field blank.', 'vakanssi' ),
				'noCsv'        => __( 'Choose the candidates CSV first. The CV zip goes up with it.', 'vakanssi' ),
				'csvChanged'   => __( 'The CSV changed while the CV files were uploading. Choose the CSV again, then click Upload.', 'vakanssi' ),
				'notZip'       => __( 'Choose a .zip file for the CV files, or leave the field blank.', 'vakanssi' ),
				/* translators: %s: size limit, e.g. "4 GB". */
				'tooBig'       => $this->error_message( 'zip_too_big' ),
				'network'      => __( 'The upload stopped: the server could not be reached after 3 tries. Check your connection, then click Upload again: it continues where it stopped.', 'vakanssi' ),
				'failed'       => __( 'The upload stopped because the server answered with an error. Click Upload to try again: it continues where it stopped.', 'vakanssi' ),
				'session'      => $this->error_message( 'session' ),
				'tooLarge'     => __( 'Your server refuses uploads this large. Ask your host to raise the upload size limit.', 'vakanssi' ),
			)
		);
	}

	/**
	 * The column step.
	 *
	 * @param array<string, mixed> $state State.
	 * @return void
	 */
	private function render_map( array $state ) {
		$fields = AtsColumnMap::fields();
		if ( AtsColumnMap::PRESET_WORKABLE === $state['preset'] ) {
			echo '<p>' . esc_html__( 'This looks like a Workable export, so its columns are already matched. Check them, then check the file.', 'vakanssi' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Choose what each column holds. Columns set to "Do not import" are left out. Several columns can go into Notes.', 'vakanssi' ) . '</p>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::CHECK_ACTION ); ?>" />
			<?php wp_nonce_field( self::CHECK_ACTION ); ?>
			<table class="widefat striped vakanssi-ats-map">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Column in the file', 'vakanssi' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Import as', 'vakanssi' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( (array) $state['headers'] as $index => $header ) : ?>
					<?php $id = 'vakanssi-ats-map-' . (int) $index; ?>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( '' !== (string) $header ? (string) $header : __( '(no heading)', 'vakanssi' ) ); ?></label></th>
						<td>
							<select id="<?php echo esc_attr( $id ); ?>" name="map[<?php echo (int) $index; ?>]">
								<option value=""><?php esc_html_e( 'Do not import', 'vakanssi' ); ?></option>
								<?php foreach ( $fields as $key => $label ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>" <?php selected( isset( $state['map'][ $index ] ) ? (string) $state['map'][ $index ] : '', $key ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p class="description"><?php esc_html_e( 'The check reads the whole file and changes nothing.', 'vakanssi' ); ?></p>
			<?php submit_button( __( 'Check the file', 'vakanssi' ) ); ?>
		</form>
		<?php
		$this->render_cancel( __( 'Cancel and delete the upload', 'vakanssi' ) );
	}

	/**
	 * The check step: what the import would do, the stage, time zone and
	 * retention choices, the rows to look at, and only then the button.
	 *
	 * @param array<string, mixed> $state State.
	 * @return void
	 */
	private function render_check( array $state ) {
		$check  = (array) $state['check'] + array(
			'not_saved'          => 0,
			'tagged'             => 0,
			'candidate_only_new' => 0,
		);
		$system = AtsColumnMap::system_name( (string) $state['preset'] );

		if ( '' !== (string) $check['error'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $this->error_message( (string) $check['error'] ) ) . '</p></div>';
			$this->render_problems( $state );
			$this->render_cancel( __( 'Cancel and delete the upload', 'vakanssi' ) );
			return;
		}

		// The same file again: one line, not a table of "already imported".
		if ( (int) $check['rows'] > 0 && (int) $check['already_imported'] >= (int) $check['rows'] ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( $this->nothing_to_import( $check ) ) . '</p></div>';
			$this->render_cancel( __( 'Cancel and delete the upload', 'vakanssi' ) );
			return;
		}
		// The CV files are gone: checking again cannot help (the check would
		// find no zip), so say what happened and offer only the way out.
		// An erased zip has its own warning at the top of the screen.
		$problem = AtsImporter::zip_problem( $state );
		if ( '' !== $problem ) {
			if ( $problem !== $this->shown_error && 'zip_erased' !== $problem ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html( $this->error_message( $problem ) ) . '</p></div>';
			}
			$this->render_cancel( __( 'Cancel and delete the upload', 'vakanssi' ) );
			return;
		}
		if ( AtsImporter::check_is_stale( $check, $state ) ) {
			if ( ! $this->stale_notice_shown ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html( $this->error_message( 'check_stale' ) ) . '</p></div>';
			}
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::CHECK_ACTION ); ?>" />
				<?php wp_nonce_field( self::CHECK_ACTION ); ?>
				<?php submit_button( __( 'Check the file again', 'vakanssi' ) ); ?>
			</form>
			<?php
			$this->render_cancel( __( 'Cancel and delete the upload', 'vakanssi' ) );
			return;
		}
		$importable = (int) $check['applications'] + (int) $check['candidate_only'] > 0;

		$lines  = array(
			/* translators: %s: number of rows. */
			sprintf( _n( '%s row read.', '%s rows read.', (int) $check['rows'], 'vakanssi' ), number_format_i18n( (int) $check['rows'] ) ),
			/* translators: %s: number of applications. */
			sprintf( _n( '%s application to add.', '%s applications to add.', (int) $check['applications'], 'vakanssi' ), number_format_i18n( (int) $check['applications'] ) ),
			/* translators: %s: number of candidates. */
			sprintf( _n( '%s new candidate.', '%s new candidates.', (int) $check['new_candidates'], 'vakanssi' ), number_format_i18n( (int) $check['new_candidates'] ) ),
			/* translators: %s: number of candidates. */
			sprintf( _n( '%s candidate already on this site, matched by email.', '%s candidates already on this site, matched by email.', (int) $check['matched_candidates'], 'vakanssi' ), number_format_i18n( (int) $check['matched_candidates'] ) ),
		);
		$lines  = array_merge( $lines, $this->cv_lines( $check ) );
		$drafts = 0;
		foreach ( (array) $check['jobs'] as $job ) {
			$drafts += (int) $job['job_id'] > 0 && get_post( (int) $job['job_id'] ) ? 0 : 1;
		}
		if ( $drafts > 0 ) {
			/* translators: %s: number of jobs. */
			$lines[] = sprintf( _n( '%s draft job will be created, closed to applications; review it under Jobs.', '%s draft jobs will be created, closed to applications; review them under Jobs.', $drafts, 'vakanssi' ), number_format_i18n( $drafts ) );
		}
		$skips = array(
			/* translators: %s: number of rows. */
			'already_imported' => _n( '%s row already imported, skipped.', '%s rows already imported, skipped.', (int) $check['already_imported'], 'vakanssi' ),
			/* translators: %s: number of rows. */
			'duplicates'       => _n( '%s row for a job the person already applied to, skipped.', '%s rows for a job the person already applied to, skipped.', (int) $check['duplicates'], 'vakanssi' ),
			/* translators: 1: number of rows, 2: why a row with no job is skipped. */
			'no_job'           => _n( '%1$s row with no job, skipped: %2$s.', '%1$s rows with no job, skipped: %2$s.', (int) $check['no_job'], 'vakanssi' ),
			/* translators: %s: number of rows. */
			'invalid'          => _n( '%s row with no name and no email, skipped.', '%s rows with no name and no email, skipped.', (int) $check['invalid'], 'vakanssi' ),
			/* translators: %s: number of rows. */
			'not_saved'        => _n( '%s row will not be saved: a value is too long for the database.', '%s rows will not be saved: a value is too long for the database.', (int) $check['not_saved'], 'vakanssi' ),
		);
		foreach ( $skips as $key => $format ) {
			if ( (int) $check[ $key ] > 0 ) {
				$lines[] = 'no_job' === $key
					? sprintf( $format, number_format_i18n( (int) $check[ $key ] ), AtsImporter::jobless_skip_reason() )
					: sprintf( $format, number_format_i18n( (int) $check[ $key ] ) );
			}
			if ( 'no_job' === $key && (int) $check['candidate_only'] > 0 ) {
				// Kept rows with no job add their details to the person;
				// only a person no other row (and no candidate here) has
				// is new.
				$lines[] = sprintf(
					/* translators: %s: number of rows. */
					_n( '%s row with no job adds no application.', '%s rows with no job add no application.', (int) $check['candidate_only'], 'vakanssi' ),
					number_format_i18n( (int) $check['candidate_only'] )
				) . ' ' . sprintf(
					/* translators: %s: number of candidates, 0 or more. */
					__( 'New candidates from these rows: %s.', 'vakanssi' ),
					number_format_i18n( (int) $check['candidate_only_new'] )
				);
			}
		}
		if ( (int) $check['tagged'] > 0 && $importable ) {
			$lines[] = AtsImporter::imports_tags()
				/* translators: %s: number of rows. */
				? sprintf( _n( '%s row has tags; they are added to the candidate.', '%s rows have tags; they are added to the candidates.', (int) $check['tagged'], 'vakanssi' ), number_format_i18n( (int) $check['tagged'] ) )
				/* translators: %s: number of rows. */
				: sprintf( _n( '%s row has tags. Tags are not imported.', '%s rows have tags. Tags are not imported.', (int) $check['tagged'], 'vakanssi' ), number_format_i18n( (int) $check['tagged'] ) );
		}
		echo '<h3>' . esc_html__( 'What the import will do', 'vakanssi' ) . '</h3><ul class="ul-disc">';
		foreach ( $lines as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ul>';

		if ( ! $importable ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( $this->nothing_to_import( $check ) ) . '</p></div>';
			$this->render_problems( $state );
			$this->render_cancel( __( 'Cancel and delete the upload', 'vakanssi' ) );
			return;
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::IMPORT_ACTION ); ?>" />
			<input type="hidden" name="check" value="<?php echo esc_attr( self::check_token( $state ) ); ?>" />
			<?php wp_nonce_field( self::IMPORT_ACTION ); ?>
			<?php $this->render_jobs( $check ); ?>
			<?php $this->render_stages( $check, $system, $state ); ?>
			<h3><?php esc_html_e( 'Dates', 'vakanssi' ); ?></h3>
			<fieldset>
				<legend class="screen-reader-text"><?php esc_html_e( 'Time zone of the dates in the file', 'vakanssi' ); ?></legend>
				<?php $zone = isset( $state['timezone'] ) && 'site' === $state['timezone'] ? 'site' : 'utc'; ?>
				<p><label><input type="radio" name="timezone" value="utc" <?php checked( $zone, 'utc' ); ?> /> <?php esc_html_e( 'The dates in the file are UTC', 'vakanssi' ); ?></label></p>
				<p><label><input type="radio" name="timezone" value="site" <?php checked( $zone, 'site' ); ?> />
				<?php
				/* translators: %s: the site's time zone, e.g. "Europe/Helsinki" or "UTC+2". */
				echo esc_html( sprintf( __( 'The dates are in this site\'s time zone (%s)', 'vakanssi' ), wp_timezone_string() ) );
				?>
				</label></p>
				<p class="description">
				<?php
				if ( AtsColumnMap::PRESET_WORKABLE === $state['preset'] ) {
					esc_html_e( 'Applications keep their original date. Workable does not say which time zone its export uses.', 'vakanssi' );
				} else {
					esc_html_e( 'Applications keep their original date. The file does not say which time zone its dates are in.', 'vakanssi' );
				}
				?>
				</p>
			</fieldset>
			<?php
			$this->render_problems( $state );
			$this->render_retention( $check, $state );
			submit_button( __( 'Import candidates', 'vakanssi' ) );
			?>
		</form>
		<?php
		$this->render_cancel( __( 'Cancel and delete the upload', 'vakanssi' ) );
	}

	/**
	 * What the check found out about the CV zip, one line per count that is
	 * not zero. Empty when no zip went with the CSV.
	 *
	 * @param array<string, mixed> $check Check summary.
	 * @return string[]
	 */
	private function cv_lines( array $check ) {
		if ( ! isset( $check['cv'] ) || ! is_array( $check['cv'] ) ) {
			return array();
		}
		$cv    = $check['cv'] + array(
			'matched'   => 0,
			'missing'   => 0,
			'ambiguous' => 0,
			'shared'    => 0,
			'refused'   => 0,
			'ignored'   => 0,
		);
		$lines = array();
		if ( (int) $cv['matched'] > 0 ) {
			/* translators: %s: number of rows. */
			$lines[] = sprintf( _n( '%s row has its CV file in the zip.', '%s rows have their CV file in the zip.', (int) $cv['matched'], 'vakanssi' ), number_format_i18n( (int) $cv['matched'] ) );
		}
		if ( (int) $cv['missing'] > 0 ) {
			/* translators: %s: number of rows. */
			$lines[] = sprintf( _n( '%s row names a CV that is not in the zip.', '%s rows name a CV that is not in the zip.', (int) $cv['missing'], 'vakanssi' ), number_format_i18n( (int) $cv['missing'] ) );
		}
		if ( (int) $cv['ambiguous'] > 0 ) {
			/* translators: %s: number of rows. */
			$lines[] = sprintf( _n( '%s row names a CV that two files in the zip match, so none is attached.', '%s rows name a CV that two files in the zip match, so none is attached.', (int) $cv['ambiguous'], 'vakanssi' ), number_format_i18n( (int) $cv['ambiguous'] ) );
		}
		if ( (int) $cv['shared'] > 0 ) {
			/* translators: %s: number of rows. */
			$lines[] = sprintf( _n( '%s row names a CV file that rows for other candidates name too, so none of them gets it.', '%s rows name a CV file that rows for other candidates name too, so none of them gets it.', (int) $cv['shared'], 'vakanssi' ), number_format_i18n( (int) $cv['shared'] ) );
		}
		if ( (int) $cv['refused'] > 0 ) {
			/* translators: %s: number of rows. */
			$lines[] = sprintf( _n( '%s row gets no CV: its file type is not accepted, the file is empty or it is over the size limit.', '%s rows get no CV: their file type is not accepted, the file is empty or it is over the size limit.', (int) $cv['refused'], 'vakanssi' ), number_format_i18n( (int) $cv['refused'] ) );
		}
		if ( (int) $cv['ignored'] > 0 ) {
			/* translators: %s: number of files. */
			$lines[] = sprintf( _n( '%s other file in the zip is not a CV and is ignored.', '%s other files in the zip are not CVs and are ignored.', (int) $cv['ignored'], 'vakanssi' ), number_format_i18n( (int) $cv['ignored'] ) );
		}

		return $lines;
	}

	/**
	 * Why a checked file has nothing to import, with the counts.
	 *
	 * @param array<string, mixed> $check Check summary.
	 * @return string
	 */
	private function nothing_to_import( array $check ) {
		$rows     = (int) $check['rows'];
		$imported = (int) $check['already_imported'];
		if ( $imported > 0 && $imported >= $rows ) {
			/* translators: %s: number of rows. */
			return sprintf( _n( 'Nothing to import: the %s row was already imported.', 'Nothing to import: all %s rows were already imported.', $rows, 'vakanssi' ), number_format_i18n( $rows ) );
		}
		if ( $imported > 0 ) {
			return sprintf(
				/* translators: 1: rows already imported, 2: rows in the file. */
				_n( 'Nothing to import: %1$s of the %2$s rows was already imported, and none of the others can be imported. The list below says why.', 'Nothing to import: %1$s of the %2$s rows were already imported, and none of the others can be imported. The list below says why.', $imported, 'vakanssi' ),
				number_format_i18n( $imported ),
				number_format_i18n( $rows )
			);
		}

		/* translators: %s: number of rows. */
		return sprintf( _n( 'Nothing to import: the %s row cannot be imported. The list below says why.', 'Nothing to import: none of the %s rows can be imported. The list below says why.', $rows, 'vakanssi' ), number_format_i18n( $rows ) );
	}

	/**
	 * The jobs table of the check step.
	 *
	 * @param array<string, mixed> $check Check summary.
	 * @return void
	 */
	private function render_jobs( array $check ) {
		if ( array() === (array) $check['jobs'] ) {
			return;
		}
		?>
		<h3><?php esc_html_e( 'Jobs', 'vakanssi' ); ?></h3>
		<table class="widefat striped">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Job in the file', 'vakanssi' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Applications', 'vakanssi' ); ?></th>
				<th scope="col"><?php esc_html_e( 'On this site', 'vakanssi' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( (array) $check['jobs'] as $job ) : ?>
				<tr>
					<td><?php echo esc_html( (string) $job['title'] ); ?></td>
					<td><?php echo esc_html( number_format_i18n( (int) $job['rows'] ) ); ?></td>
					<td>
					<?php
					$job_id = (int) $job['job_id'];
					if ( $job_id > 0 && get_post( $job_id ) ) {
						$status = get_post_status_object( (string) get_post_status( $job_id ) );
						$title  = JobTitle::label( html_entity_decode( get_the_title( $job_id ), ENT_QUOTES, 'UTF-8' ) );
						$label  = $status ? (string) $status->label : (string) get_post_status( $job_id );
						// A job closed by its date (as an earlier import's
						// drafts are) says so, without that date: the import
						// made it up to close the job.
						$closed = JobEligibility::closed_by_expiry( $job_id, (string) get_post_meta( $job_id, JobFields::META_VALID_THROUGH, true ) );
						echo esc_html(
							$closed
								/* translators: 1: job title on this site, 2: its status, e.g. "Draft". */
								? sprintf( __( 'Matches %1$s (%2$s, closed to applications)', 'vakanssi' ), $title, $label )
								/* translators: 1: job title on this site, 2: its status, e.g. "Published". */
								: sprintf( __( 'Matches %1$s (%2$s)', 'vakanssi' ), $title, $label )
						);
					} else {
						esc_html_e( 'No match: will be created as a draft job', 'vakanssi' );
					}
					?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * The stages table of the check step.
	 *
	 * @param array<string, mixed> $check  Check summary.
	 * @param string               $system Name of the other system.
	 * @param array<string, mixed> $state  State (stage choices already made).
	 * @return void
	 */
	private function render_stages( array $check, $system, array $state ) {
		$template = ( new StageService() )->for_job( 0 );
		?>
		<h3><?php esc_html_e( 'Stages', 'vakanssi' ); ?></h3>
		<?php if ( array() !== (array) $check['stages'] ) : ?>
			<table class="widefat striped">
				<thead><tr>
					<th scope="col">
					<?php
					/* translators: %s: name of the other system, e.g. "Workable". */
					echo esc_html( sprintf( __( 'Stage in %s', 'vakanssi' ), $system ) );
					?>
					</th>
					<th scope="col"><?php esc_html_e( 'Applications', 'vakanssi' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Import into', 'vakanssi' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( (array) $check['stages'] as $index => $stage ) : ?>
					<?php
					$id       = 'vakanssi-ats-stage-' . (int) $index;
					$fold     = AtsStages::fold( (string) $stage['value'] );
					$selected = isset( $state['stage_map'][ $fold ] ) ? (int) $state['stage_map'][ $fold ] : (int) $stage['guess'];
					?>
					<tr>
						<td><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( '' !== (string) $stage['value'] ? (string) $stage['value'] : __( '(no stage)', 'vakanssi' ) ); ?></label></td>
						<td><?php echo esc_html( number_format_i18n( (int) $stage['rows'] ) ); ?></td>
						<td>
							<select id="<?php echo esc_attr( $id ); ?>" name="stage[<?php echo (int) $index; ?>]">
								<?php foreach ( $template as $option ) : ?>
									<option value="<?php echo (int) $option['id']; ?>" <?php selected( $selected, (int) $option['id'] ); ?>><?php echo esc_html( (string) $option['name'] ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
		if ( (int) $check['disqualified'] > 0 ) {
			$lost = AtsStages::lost_stage( $template );
			$name = '';
			foreach ( $template as $option ) {
				if ( (int) $option['id'] === $lost ) {
					$name = (string) $option['name'];
				}
			}
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: number of applications, 2: stage name, e.g. "Rejected". */
					_n( '%1$s disqualified application goes to %2$s. Its stage in the other system is kept in its note.', '%1$s disqualified applications go to %2$s. Their stage in the other system is kept in their note.', (int) $check['disqualified'], 'vakanssi' ),
					number_format_i18n( (int) $check['disqualified'] ),
					$name
				)
			) . '</p>';
		}
	}

	/**
	 * The retention warning, as the plugin importers show it, and the choice
	 * the import needs: count the retention period from the import, or from
	 * each application's original date. No default: an export from another
	 * system is mostly older than a typical retention period, and counting
	 * from the original dates anonymises those applications at the next
	 * daily clean-up.
	 *
	 * @param array<string, mixed> $check Check summary.
	 * @param array<string, mixed> $state State (a choice already made).
	 * @return void
	 */
	private function render_retention( array $check, array $state ) {
		$count   = (int) $check['retention_utc'];
		$privacy = vakanssi_module_active( 'privacy' );
		$months  = AbstractSource::import_retention_months();
		$period  = sprintf(
			/* translators: %s: number of months. */
			_n( '%s month', '%s months', $months, 'vakanssi' ),
			number_format_i18n( $months )
		);
		$chosen = isset( $state['retention'] ) ? (string) $state['retention'] : '';
		echo '<h3>' . esc_html__( 'Retention', 'vakanssi' ) . '</h3>';
		if ( $count > 0 && $privacy ) {
			$url = admin_url( 'admin.php?page=' . Admin::MENU_SLUG . '-settings&tab=general#card-retention' );
			?>
			<div class="notice notice-warning inline vakanssi-import-retention-notice">
				<p><strong>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: number of applications. */
						_n( '%s application is older than this site\'s retention period.', '%s applications are older than this site\'s retention period.', $count, 'vakanssi' ),
						number_format_i18n( $count )
					)
				);
				?>
				</strong><br />
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: retention period (e.g. "6 months"). */
						__( 'The retention period here is %s. Choose below whether it counts from the import or from each application\'s original date.', 'vakanssi' ),
						$period
					)
				);
				if ( (int) $check['retention_site'] !== $count ) {
					echo ' ' . esc_html(
						sprintf(
							/* translators: %s: number of applications. */
							__( 'If the dates are in this site\'s time zone, the number is %s.', 'vakanssi' ),
							number_format_i18n( (int) $check['retention_site'] )
						)
					);
				}
				?>
				</p>
				<p><a href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Change the retention period', 'vakanssi' ); ?></a></p>
			</div>
			<?php
		}

		if ( ! $privacy ) {
			$original = __( 'Count it from each application\'s original date', 'vakanssi' );
		} elseif ( $count > 0 ) {
			$original = sprintf(
				/* translators: 1: number of applications, 2: retention period (e.g. "6 months"). */
				_n( 'Count it from each application\'s original date: %1$s older than %2$s will be anonymised at the next daily clean-up', 'Count it from each application\'s original date: %1$s older than %2$s will be anonymised at the next daily clean-up', $count, 'vakanssi' ),
				number_format_i18n( $count ),
				$period
			);
		} else {
			$original = sprintf(
				/* translators: %s: retention period (e.g. "6 months"). */
				__( 'Count it from each application\'s original date: none is older than %s yet', 'vakanssi' ),
				$period
			);
		}
		?>
		<fieldset>
			<legend class="screen-reader-text"><?php esc_html_e( 'Where the retention period of imported applications starts', 'vakanssi' ); ?></legend>
			<p><label><input type="radio" name="retention" value="import" required="required" <?php checked( $chosen, 'import' ); ?> /> <?php esc_html_e( 'Count the retention period from today (the import date)', 'vakanssi' ); ?></label></p>
			<p><label><input type="radio" name="retention" value="original" <?php checked( $chosen, 'original' ); ?> /> <?php echo esc_html( $original ); ?></label></p>
			<p class="description"><?php esc_html_e( 'Choose one to import. Either way the applications keep their original dates on screen.', 'vakanssi' ); ?></p>
		</fieldset>
		<?php
	}

	/**
	 * The first report rows and the download link.
	 *
	 * @param array<string, mixed> $state State.
	 * @return void
	 */
	private function render_problems( array $state ) {
		$path = ( new AtsStore() )->path( isset( $state['report'] ) ? $state['report'] : '' );
		$rows = false === $path ? array() : AtsReport::head( $path );
		if ( array() === $rows ) {
			return;
		}
		// The CV column is there only for an import with a CV zip.
		$with_cv = isset( $state['check']['cv'] );
		$url     = wp_nonce_url( add_query_arg( 'action', self::REPORT_ACTION, admin_url( 'admin-post.php' ) ), self::REPORT_ACTION );
		?>
		<h3><?php esc_html_e( 'Rows to look at', 'vakanssi' ); ?></h3>
		<p>
			<?php
			/* translators: %d: number of rows shown. */
			echo esc_html( sprintf( __( 'The first %d are shown here; the report has them all.', 'vakanssi' ), AtsReport::SCREEN_ROWS ) );
			?>
			<a href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Download the report (CSV)', 'vakanssi' ); ?></a>
		</p>
		<table class="widefat striped">
			<thead><tr>
				<?php foreach ( AtsReport::header( $with_cv ) as $label ) : ?>
					<th scope="col"><?php echo esc_html( $label ); ?></th>
				<?php endforeach; ?>
			</tr></thead>
			<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td>
					<?php
					/* translators: %s: line number in the file. */
					echo esc_html( sprintf( __( 'Line %s', 'vakanssi' ), (string) $row[0] ) );
					?>
					</td>
					<td><?php echo esc_html( (string) $row[1] ); ?></td>
					<td><?php echo esc_html( (string) $row[2] ); ?></td>
					<td><?php echo esc_html( (string) $row[3] ); ?></td>
					<?php if ( $with_cv ) : ?>
						<td><?php echo esc_html( (string) $row[4] ); ?></td>
					<?php endif; ?>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Progress while importing, with the form that continues.
	 *
	 * @param array<string, mixed> $state    State.
	 * @param bool                 $continue Whether the redirect's nonce verified, so it continues by itself.
	 * @return void
	 */
	private function render_progress( array $state, $continue ) {
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: rows done, 2: rows in the file. */
				__( 'Importing: %1$s of %2$s rows done. You can close this page and continue later.', 'vakanssi' ),
				number_format_i18n( (int) $state['cursor']['rows'] ),
				number_format_i18n( (int) $state['check']['rows'] )
			)
		) . '</p>';
		// No way to continue while the CV files this import needs are gone:
		// it would only stop again.
		$problem = AtsImporter::zip_problem( $state );
		if ( '' !== $problem ) {
			if ( '' === $this->shown_error ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html( $this->error_message( $problem ) ) . '</p></div>';
			}
		} else {
			?>
		<form id="vakanssi-ats-continue" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::IMPORT_ACTION ); ?>" />
			<?php wp_nonce_field( self::IMPORT_ACTION ); ?>
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Continue import', 'vakanssi' ); ?></button>
		</form>
			<?php
			if ( $continue ) {
				ImportAssets::enqueue_auto_continue( 'vakanssi-ats-continue' );
			}
		}
		$zip = ! empty( $state['zip']['file'] );
		$this->render_cancel(
			$zip ? __( 'Stop and delete the uploaded files', 'vakanssi' ) : __( 'Stop and delete the uploaded file', 'vakanssi' ),
			'',
			$zip
				? __( 'Candidates and applications already imported stay; only the uploaded files and the report are deleted. To finish later, upload the same files again: rows already imported are skipped.', 'vakanssi' )
				: __( 'Candidates and applications already imported stay; only the uploaded file and its report are deleted. To finish later, upload the same file again: rows already imported are skipped.', 'vakanssi' )
		);
	}

	/**
	 * The summary after the import.
	 *
	 * @param array<string, mixed> $state State.
	 * @return void
	 */
	private function render_done( array $state ) {
		$totals       = (array) $state['totals'];
		$applications = (int) $totals['applications'];
		$candidates   = (int) $totals['candidates_created'];
		$jobs         = (int) $totals['jobs_created'];
		echo '<div class="notice notice-success inline"><p>' . esc_html(
			sprintf(
				/* translators: 1: e.g. "3 applications", 2: e.g. "2 new candidates", 3: e.g. "1 draft job created". */
				__( 'Import finished: %1$s, %2$s, %3$s.', 'vakanssi' ),
				/* translators: %s: number of applications. */
				sprintf( _n( '%s application', '%s applications', $applications, 'vakanssi' ), number_format_i18n( $applications ) ),
				/* translators: %s: number of candidates. */
				sprintf( _n( '%s new candidate', '%s new candidates', $candidates, 'vakanssi' ), number_format_i18n( $candidates ) ),
				/* translators: %s: number of jobs. */
				sprintf( _n( '%s draft job created', '%s draft jobs created', $jobs, 'vakanssi' ), number_format_i18n( $jobs ) )
			)
		) . '</p></div>';
		$skipped = (int) $totals['already_imported'] + (int) $totals['duplicates'] + (int) $totals['no_job'] + (int) $totals['invalid'] + (int) $totals['vetoed'] + ( isset( $totals['not_saved'] ) ? (int) $totals['not_saved'] : 0 );
		if ( $skipped > 0 ) {
			/* translators: %s: number of rows. */
			echo '<p>' . esc_html( sprintf( _n( '%s row was skipped. The report says why.', '%s rows were skipped. The report says why.', $skipped, 'vakanssi' ), number_format_i18n( $skipped ) ) ) . '</p>';
		}
		if ( (int) $totals['jobs_created'] > 0 ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: number of jobs. */
					_n( '%s draft job was created, closed to applications; review it under Jobs.', '%s draft jobs were created, closed to applications; review them under Jobs.', (int) $totals['jobs_created'], 'vakanssi' ),
					number_format_i18n( (int) $totals['jobs_created'] )
				)
			) . ' <a href="' . esc_url( admin_url( 'edit.php?post_type=vakanssi_job&post_status=draft' ) ) . '">' . esc_html__( 'Review the draft jobs', 'vakanssi' ) . '</a></p>';
		}
		if ( isset( $state['check']['cv'] ) ) {
			$attached = isset( $totals['cvs_attached'] ) ? (int) $totals['cvs_attached'] : 0;
			$without  = isset( $totals['cvs_not_attached'] ) ? (int) $totals['cvs_not_attached'] : 0;
			/* translators: %s: number of CV files. */
			echo '<p>' . esc_html( sprintf( _n( '%s CV file was attached.', '%s CV files were attached.', $attached, 'vakanssi' ), number_format_i18n( $attached ) ) );
			if ( $without > 0 ) {
				/* translators: %s: number of rows. */
				echo ' ' . esc_html( sprintf( _n( '%s row named a CV that could not be attached. The report says why.', '%s rows named a CV that could not be attached. The report says why.', $without, 'vakanssi' ), number_format_i18n( $without ) ) );
			}
			echo '</p>';
		}
		$this->render_problems( $state );
		$zip = ! empty( $state['zip']['file'] );
		echo '<p>' . esc_html( $zip ? __( 'If you do not delete them, the daily clean-up deletes the uploaded files and the report 7 days after the last change, and deactivating the plugin deletes them too.', 'vakanssi' ) : __( 'If you do not delete them, the daily clean-up deletes the uploaded file and the report 7 days after the last change, and deactivating the plugin deletes them too.', 'vakanssi' ) ) . '</p>';
		$this->render_cancel(
			$zip ? __( 'Delete the uploaded files and report now', 'vakanssi' ) : __( 'Delete the uploaded file and report now', 'vakanssi' ),
			'button-primary',
			__( 'The imported candidates and applications stay.', 'vakanssi' )
		);
	}

	/**
	 * The form that deletes the upload and the report.
	 *
	 * @param string $label Button label.
	 * @param string $class Button class.
	 * @param string $note  What stays, shown beside the button ('' for none).
	 * @return void
	 */
	private function render_cancel( $label, $class = '', $note = '' ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::CANCEL_ACTION ); ?>" />
			<?php wp_nonce_field( self::CANCEL_ACTION ); ?>
			<p>
				<button type="submit" class="button <?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
				<?php if ( '' !== $note ) : ?>
					<span class="description"><?php echo esc_html( $note ); ?></span>
				<?php endif; ?>
			</p>
		</form>
		<?php
	}

	/**
	 * An error code as a sentence.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	private function error_message( $code ) {
		$messages = array(
			'no_file'                 => __( 'No file was uploaded.', 'vakanssi' ),
			'upload_failed'           => __( 'The upload failed. Please try again.', 'vakanssi' ),
			'not_uploaded'            => __( 'The upload was not valid.', 'vakanssi' ),
			'not_csv'                 => __( 'Please upload a .csv file.', 'vakanssi' ),
			'empty'                   => __( 'That file is empty.', 'vakanssi' ),
			'too_big'                 => sprintf(
				/* translators: %s: size limit, e.g. "50 MB". */
				__( 'That file is larger than the %s limit.', 'vakanssi' ),
				size_format( AtsStore::effective_limit() )
			),
			'not_text'                => __( 'That file is not a text CSV.', 'vakanssi' ),
			'utf16'                   => __( 'This file is saved as UTF-16, which the import cannot read. In Excel, save as CSV UTF-8 and upload that file.', 'vakanssi' ),
			'storage_exposed'         => __( 'The upload was refused: the private storage folder answers direct web requests, so anyone who guessed the file\'s name could download your candidates\' details.', 'vakanssi' ),
			'retention_choice'        => __( 'Choose where the retention period starts (today, or each application\'s original date), then import.', 'vakanssi' ),
			'parse_failed'            => __( 'The CSV could not be read. Check it has a header row.', 'vakanssi' ),
			'no_rows'                 => __( 'The file has a header row but no candidates.', 'vakanssi' ),
			'storage'                 => __( 'The file could not be saved in the private storage folder. Check Tools, Status.', 'vakanssi' ),
			'expired'                 => __( 'The upload is no longer there. Please upload the file again.', 'vakanssi' ),
			'no_identity_column'      => __( 'Choose at least one column for the name or the email, so people can be told apart.', 'vakanssi' ),
			'too_many_rows'           => sprintf(
				/* translators: %s: row limit, e.g. "100,000". */
				__( 'The file has more than %s rows. Split it into smaller files and import each one; a row already imported from one part is skipped in another.', 'vakanssi' ),
				number_format_i18n( AtsImporter::max_rows() )
			),
			'too_many_stages'         => __( 'The stage column has more than 100 different values. Check that the right column is set to Stage.', 'vakanssi' ),
			'too_many_jobs'           => __( 'The job column has more than 2,000 different values. Check that the right column is set to Job title.', 'vakanssi' ),
			'too_many_cv_conflicts'   => __( 'More than 2,000 CV files are named by two or more rows. Check that the right column is set to CV file name.', 'vakanssi' ),
			'locked'                  => __( 'Another import batch is running. Please wait a minute and continue.', 'vakanssi' ),
			'upload_busy'             => __( 'The file was not kept: a step of your import is running right now. Wait until the import finishes or stop it, then upload the file again.', 'vakanssi' ),
			'busy'                    => __( 'A step of your import is already running. Reload this page in a moment to see where it stands.', 'vakanssi' ),
			'busy_delete'             => __( 'Nothing was deleted: a step of your import is running right now. Reload this page in a moment and try again.', 'vakanssi' ),
			'moved_on'                => __( 'That page was out of date: your import had already moved on. This is where it stands now.', 'vakanssi' ),
			'upload_not_saved'        => __( 'The file was not kept: it could not be recorded in the database. Please upload it again.', 'vakanssi' ),
			'columns_not_saved'       => __( 'The column choices could not be saved in the database. Please choose the columns again.', 'vakanssi' ),
			'check_not_saved'         => __( 'The check could not be saved in the database, so its result was not kept. Please check the file again.', 'vakanssi' ),
			'choices_not_saved'       => __( 'Your choices could not be saved in the database, so nothing was imported. Please try again.', 'vakanssi' ),
			'batch_failed'            => __( 'The import could not record how far it got, so the last batch was undone and nothing from it was kept. Continue to try it again.', 'vakanssi' ),
			'check_stale'             => __( 'This check is out of date: a setting changed or the plugin was updated since it ran. Check the file again.', 'vakanssi' ),
			'already_done'            => __( 'This import has already finished.', 'vakanssi' ),
			'zip_missing'             => __( 'The CV files uploaded with this CSV are gone (the clean-up or a privacy erasure removed them), so the import stopped: it never imports without the CVs you chose. Cancel this import and upload the CSV and the zip again. Rows already imported are skipped then, and do not get their CVs.', 'vakanssi' ),
			'zip_erased'              => __( 'A privacy request deleted the CV files uploaded with this CSV, so this import cannot go on from here. Cancel it, then upload the CSV again with a new zip, or without one to import the candidates with no CVs. Rows already imported are skipped then, and do not get their CVs.', 'vakanssi' ),
			'zip_different'           => __( 'The CV files are no longer the ones this import was checked with, so the import stopped. Cancel this import and upload the CSV and the zip again.', 'vakanssi' ),
			'zip_storage_exposed'     => __( 'The CV files were not imported: the private storage folder answers direct web requests, so anyone who guessed a CV\'s name could download it. Fix the storage folder (see Tools, Status), then continue. Or cancel and import the candidates without the zip.', 'vakanssi' ),
			'zip_unreadable'          => __( 'The uploaded CV files can no longer be read as a zip. Cancel this import and upload the CSV and the zip again.', 'vakanssi' ),
			'zip_changed'             => __( 'Nothing was uploaded: the CV files were replaced or deleted (in another tab, or by the clean-up) before the CSV arrived. Choose both files again.', 'vakanssi' ),
			'zip_too_big'             => sprintf(
				/* translators: %s: size limit, e.g. "4 GB". */
				__( 'That zip is larger than the %s limit. Only the CV files in it are used: zip just those (for a Workable export, the resumes folder) and upload that zip.', 'vakanssi' ),
				size_format( AtsZip::max_bytes() )
			),
			'disk_full'               => __( 'The server does not have enough free disk space for this zip: it needs twice the zip\'s size. Free some space or ask your host, then click Upload again.', 'vakanssi' ),
			'zip_invalid'             => __( 'That file is not a complete zip, so it was deleted. Check that the export downloaded fully and opens on your computer, then upload it again.', 'vakanssi' ),
			'zip_layout'              => __( 'That zip has extra data the import cannot read safely, so it was deleted. Export the CV files again, or zip just the CV files again, then upload the new zip.', 'vakanssi' ),
			'zip_empty'               => __( 'That zip has no files in it, so it was deleted. Choose the zip of CV files from your export, or leave the field blank.', 'vakanssi' ),
			'zip_too_many_entries'    => sprintf(
				/* translators: %s: most files a zip may hold, e.g. "200,000". */
				__( 'That zip holds more than %s files, so it was deleted. Zip only the CV files (for a Workable export, the resumes folder) and upload that zip.', 'vakanssi' ),
				number_format_i18n( AtsZip::max_entries() )
			),
			'zip_directory_too_large' => sprintf(
				/* translators: %s: size limit, e.g. "64 MB". */
				__( 'That zip\'s list of files is larger than %s, too large to check safely, so it was deleted. Zip only the CV files (for a Workable export, the resumes folder) and upload that zip.', 'vakanssi' ),
				size_format( AtsZip::max_directory_bytes() )
			),
			'zip_off'                 => __( 'Uploading CV files is not available yet.', 'vakanssi' ),
			'zip_unsupported'         => __( 'This server cannot open zip files (the PHP zip extension is missing). Ask your host to turn it on, or import the candidates without their CVs.', 'vakanssi' ),
			'zip_local_storage'       => __( 'The CV zip needs storage on this server\'s own disk, and this site keeps its uploads on a remote service. Import the candidates without the zip, or ask your developer to point the Vakanssi storage folder at a local path.', 'vakanssi' ),
			'zip_gone'                => __( 'This upload of CV files was deleted (cancelled, or cleaned up after 7 days untouched). Choose the zip again to start over.', 'vakanssi' ),
			'zip_replaced'            => __( 'This upload stopped because CV files chosen in another tab or window replaced it. Carry on in that tab, or choose the zip here again to replace the other upload.', 'vakanssi' ),
			'zip_moved_on'            => __( 'Your import has already moved past the upload step in another tab. Reload this page to see where it stands.', 'vakanssi' ),
			'zip_busy'                => __( 'The CV files could not be sent: another step of your import is running right now, perhaps in another tab. Wait a moment, then click Upload again.', 'vakanssi' ),
			'zip_not_saved'           => __( 'The upload of CV files could not be recorded in the database. Click Upload to try again.', 'vakanssi' ),
			'bad_chunk'               => __( 'The server refused a piece of the upload. Reload this page and choose the zip again.', 'vakanssi' ),
			'forbidden'               => __( 'You are not allowed to import candidates.', 'vakanssi' ),
			'session'                 => __( 'Your session has expired. Reload this page, then click Upload again: the upload continues where it stopped.', 'vakanssi' ),
		);

		return isset( $messages[ $code ] ) ? $messages[ $code ] : __( 'Something went wrong.', 'vakanssi' );
	}
}
