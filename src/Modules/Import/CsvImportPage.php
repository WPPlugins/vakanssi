<?php
/**
 * CSV job importer admin screen + handlers.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import;

use Vakanssi\Modules\Import\Csv\CsvParser;
use Vakanssi\Modules\Import\Csv\CsvTemplate;
use Vakanssi\Modules\Import\ImportLog;
use Vakanssi\Security\Capabilities;
use Vakanssi\Support\CsvDownload;
use Vakanssi\Support\UploadedFile;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CSV job importer: upload → map → import, all gated by MANAGE_SETTINGS.
 * Hosted inline in Hiring → Tools → Import (see {@see render_body()} and
 * {@see \Vakanssi\Admin\Admin::render_tools_import()}). In-flight parsed rows
 * live in a per-user transient.
 */
class CsvImportPage {

	const SLUG             = 'vakanssi-import-csv';
	const UPLOAD_ACTION    = 'vakanssi_csv_upload';
	const RUN_ACTION       = 'vakanssi_csv_run';
	const TEMPLATE_ACTION  = 'vakanssi_csv_template';
	const TRANSIENT_PREFIX = 'vakanssi_csv_import_';
	const LOCK_PREFIX      = 'vakanssi_csv_import_lock_';

	/**
	 * Nonce action carried by the redirect after a batch that left rows to
	 * import. Only a request that carries it auto-submits the next batch; see
	 * {@see render_body()}.
	 */
	const CONTINUE_NONCE = 'vakanssi_csv_import_continue';

	/**
	 * Default idle-TTL (seconds) for the stored upload/mapping state. An
	 * admin who paused at the mapping screen for longer than the original 1
	 * hour had to re-upload the file; a day gives real headroom for a normal
	 * pause (lunch, an interruption, coming back the next morning) while
	 * still bounding how long a forgotten upload lingers. Filterable via
	 * `vakanssi/csv_import/mapping_ttl` — see {@see ttl()}.
	 */
	const DEFAULT_TRANSIENT_TTL = DAY_IN_SECONDS;

	/**
	 * How many rows the duplicate pre-check samples before the map step.
	 *
	 * The check runs one title lookup per row, so it cannot scan a whole large
	 * file. Anything longer than this is reported as a sample, never as a total.
	 */
	const DUPLICATE_SAMPLE = 200;

	/**
	 * The idle-TTL (seconds) for the stored upload/mapping state.
	 *
	 * @return int
	 */
	public static function ttl() {
		/**
		 * Filters the idle-TTL (seconds) for the CSV importer's stored
		 * upload/mapping state — how long an admin can sit on the mapping
		 * screen before having to re-upload the file.
		 *
		 * @param int $ttl Seconds. Default: a day.
		 */
		return max( MINUTE_IN_SECONDS, (int) apply_filters( 'vakanssi/csv_import/mapping_ttl', self::DEFAULT_TRANSIENT_TTL ) );
	}

	/**
	 * The largest CSV the importer accepts, in bytes.
	 *
	 * One reader for the upload check and the error message, so the limit the
	 * message names is the one that refused the file.
	 *
	 * @return int
	 */
	public static function max_bytes() {
		return (int) apply_filters( 'vakanssi/csv_import/max_bytes', 5 * MB_IN_BYTES );
	}

	/**
	 * The size limit to name in the "too large" message: the smaller of the
	 * importer's own limit and the largest upload PHP accepts
	 * (upload_max_filesize and post_max_size). A file over either is refused,
	 * so the smaller one is the real limit.
	 *
	 * Read from PHP directly, not through wp_max_upload_size(): on multisite
	 * that also applies the network's media upload quota (core's
	 * upload_size_limit_filter), which this importer never checks.
	 *
	 * @return int
	 */
	public static function effective_limit() {
		$limit = self::max_bytes();
		foreach ( array( 'upload_max_filesize', 'post_max_size' ) as $directive ) {
			$server = (int) wp_convert_hr_to_bytes( (string) ini_get( $directive ) );
			if ( $server > 0 ) {
				$limit = min( $limit, $server );
			}
		}

		return $limit;
	}

	/**
	 * Hook the admin-post handlers.
	 *
	 * No longer registers a visible (or hidden) submenu — the CSV importer is
	 * hosted inline in Hiring → Tools → Import (see
	 * {@see \Vakanssi\Admin\Admin::render_tools_import()}), which calls
	 * {@see render_body()} directly. A bookmark to the old standalone page
	 * (`vakanssi-import-csv`) is caught by the legacy-slug redirect (see
	 * {@see \Vakanssi\Admin\Admin::legacy_settings_redirect_url()}), which
	 * fires on `admin_page_access_denied` precisely because no page is
	 * registered under this slug any more.
	 */
	public function register() {
		add_action( 'admin_post_' . self::TEMPLATE_ACTION, array( $this, 'handle_template' ) );
		add_action( 'admin_post_' . self::UPLOAD_ACTION, array( $this, 'handle_upload' ) );
		add_action( 'admin_post_' . self::RUN_ACTION, array( $this, 'handle_run' ) );
	}

	/**
	 * Capability gate for every handler.
	 */
	protected function guard() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to import jobs.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Genuine-upload check (wrapped so tests can override).
	 *
	 * @param string $tmp Temp path.
	 * @return bool
	 */
	protected function is_genuine_upload( $tmp ) {
		return is_uploaded_file( $tmp );
	}

	/**
	 * The batch lock's option name — SITE-WIDE, not per user.
	 *
	 * It was per user, which made it useless against the case it actually
	 * needs to cover. Two admins running the same export file at the same
	 * moment each held their own lock, so neither batch serialised and the
	 * "skip rows that match a job you already have" check — a plain read of
	 * jobs that the other batch had not committed yet — passed for both:
	 * measured live, every job in the file was created TWICE, and both admins
	 * were told the import was done. Run sequentially the same two imports
	 * correctly produce one job each, so the duplicate is purely the race.
	 *
	 * The per-user CURSOR ({@see TRANSIENT_PREFIX}) stays per user — each
	 * admin has their own uploaded file and their own position in it. Only the
	 * job-creating batch needs to be one-at-a-time.
	 *
	 * @return string
	 */
	private function lock_name() {
		return self::LOCK_PREFIX . 'site';
	}

	/**
	 * Acquire the batch lock.
	 *
	 * A batch can arrive from two auto-continue loops at once (two browser
	 * tabs, or a bfcache-restored tab whose auto-continue timer fires again),
	 * or from two different admins importing at the same time. The transient
	 * cursor is a plain read-modify-write, and the duplicate-job check reads
	 * jobs a concurrent batch has not committed yet, so a second concurrent
	 * batch double-creates jobs. add_option() is an INSERT — an atomic
	 * acquire; stale locks from crashed requests expire after 5 minutes.
	 *
	 * @return bool
	 */
	private function acquire_lock() {
		$name = $this->lock_name();
		$held = (int) get_option( $name, 0 );

		if ( $held > 0 && time() - $held < 5 * MINUTE_IN_SECONDS ) {
			return false;
		}
		if ( $held > 0 ) {
			// Stale lock from a crashed request: take it over.
			return update_option( $name, time(), false );
		}

		return add_option( $name, time(), '', false );
	}

	/**
	 * Stream the downloadable template CSV.
	 */
	public function handle_template() {
		$this->guard();
		check_admin_referer( self::TEMPLATE_ACTION );
		CsvDownload::stream( CsvTemplate::FILENAME, CsvTemplate::rows() );
	}

	/**
	 * Validate + parse an uploaded CSV, store it in the per-user transient, and
	 * redirect to the mapping step. Every failure redirects with a `csv_error`.
	 */
	public function handle_upload() {
		$this->guard();
		check_admin_referer( self::UPLOAD_ACTION );

		// The upload's $_FILES leaves, read below the nonce check. A field
		// posted as a list has no single name, so UploadedFile returns null
		// and the upload is refused as no file.
		$file  = UploadedFile::normalise(
			array(
				'name'     => isset( $_FILES['vakanssi_csv']['name'] ) && is_string( $_FILES['vakanssi_csv']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['vakanssi_csv']['name'] ) ) : null,
				'type'     => isset( $_FILES['vakanssi_csv']['type'] ) ? sanitize_text_field( wp_unslash( $_FILES['vakanssi_csv']['type'] ) ) : '',
				'tmp_name' => isset( $_FILES['vakanssi_csv']['tmp_name'] ) && is_string( $_FILES['vakanssi_csv']['tmp_name'] ) ? sanitize_text_field( $_FILES['vakanssi_csv']['tmp_name'] ) : '',
				'error'    => isset( $_FILES['vakanssi_csv']['error'] ) ? (int) $_FILES['vakanssi_csv']['error'] : UPLOAD_ERR_NO_FILE,
				'size'     => isset( $_FILES['vakanssi_csv']['size'] ) ? (int) $_FILES['vakanssi_csv']['size'] : 0,
			)
		);
		$error = $this->validate_and_parse( $file );

		if ( is_string( $error ) ) {
			$this->redirect( array( 'csv_error' => $error ) );
		}
		$this->redirect( array( 'step' => 'map' ) );
	}

	/**
	 * @param array|null $file $_FILES entry.
	 * @return string|true  Error code string, or true when parsed + stored.
	 */
	private function validate_and_parse( $file ) {
		if ( ! is_array( $file ) || ! isset( $file['tmp_name'], $file['name'], $file['error'] ) ) {
			return 'no_file';
		}
		// Over PHP's own upload limit (upload_max_filesize, or a form's
		// MAX_FILE_SIZE) the file never arrives: that is "too large", not a
		// failed upload.
		if ( in_array( (int) $file['error'], array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
			return 'too_big';
		}
		if ( UPLOAD_ERR_OK !== (int) $file['error'] ) {
			return 'upload_failed';
		}
		$tmp = (string) $file['tmp_name'];
		if ( ! $this->is_genuine_upload( $tmp ) ) {
			return 'not_uploaded';
		}
		$name = sanitize_file_name( (string) $file['name'] );
		if ( 'csv' !== strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
			return 'not_csv';
		}
		// A zero-byte file arrives as a normal upload (error 0, size 0); it is
		// not "too large" and must not be called that.
		if ( (int) $file['size'] <= 0 ) {
			return 'empty';
		}
		if ( (int) $file['size'] > self::max_bytes() ) {
			return 'too_big';
		}

		$content = file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a validated local upload.
		if ( false === $content || false !== strpos( $content, "\0" ) ) {
			return 'not_text'; // null byte => binary, not a CSV.
		}

		$parsed = CsvParser::parse( $content, (int) apply_filters( 'vakanssi/csv_import/max_rows', 2000 ) );
		if ( '' !== $parsed['error'] ) {
			return 'parse_failed';
		}

		$ttl = self::ttl();
		set_transient(
			self::TRANSIENT_PREFIX . get_current_user_id(),
			array(
				'headers'    => $parsed['headers'],
				'rows'       => $parsed['rows'],
				'lines'      => $parsed['lines'],
				'truncated'  => $parsed['truncated'],
				'expires_at' => time() + $ttl,
			),
			$ttl
		);
		return true;
	}

	/**
	 * Run one import batch from the stored cursor.
	 */
	public function handle_run() {
		$this->guard();
		check_admin_referer( self::RUN_ACTION );

		$key    = self::TRANSIENT_PREFIX . get_current_user_id();
		$stored = get_transient( $key );
		if ( ! is_array( $stored ) || empty( $stored['rows'] ) ) {
			$this->redirect( array( 'csv_error' => 'expired' ) );
		}

		// Two tabs (or a bfcache-restored auto-continue timer) could otherwise
		// both read the same cursor and double-create jobs; see acquire_lock().
		if ( ! $this->acquire_lock() ) {
			$this->redirect( array( 'csv_error' => 'locked' ) );
		}

		try {
			$fields = \Vakanssi\Modules\Import\Csv\ColumnMap::fields();
			$map    = array();
			// Each value is a single column-mapping choice (a <select>'s posted
			// value), never multi-line, so a coarse sanitize_text_field() pass is
			// safe ahead of the sanitize_key() + allowlist intersection below,
			// which is what actually constrains it.
			$raw = isset( $_POST['map'] ) && is_array( $_POST['map'] ) ? map_deep( wp_unslash( $_POST['map'] ), 'sanitize_text_field' ) : array();
			foreach ( $raw as $index => $field ) {
				$field = sanitize_key( (string) $field );
				if ( '' !== $field && isset( $fields[ $field ] ) ) {
					$map[ (int) $index ] = $field;
				}
			}

			$publish       = ! empty( $_POST['publish'] );
			$skip_existing = ! empty( $_POST['skip_existing'] );
			if ( array() === $map && isset( $stored['map'] ) && is_array( $stored['map'] ) ) {
				$map           = $stored['map'];
				$publish       = ! empty( $stored['publish'] );
				$skip_existing = ! empty( $stored['skip_existing'] );
			}
			$cursor  = isset( $stored['cursor'] ) ? (int) $stored['cursor'] : 0;
			$created = isset( $stored['created'] ) ? (int) $stored['created'] : 0;
			$skipped = isset( $stored['skipped'] ) ? (int) $stored['skipped'] : 0;
			$batch   = (int) apply_filters( 'vakanssi/csv_import/batch_size', 25 );

			// Fresh import (first batch): clear the prior csv log so the summary
			// reflects only this run.
			if ( 0 === $cursor ) {
				delete_option( 'vakanssi_import_log_' . \Vakanssi\Modules\Import\Csv\CsvImportRunner::SOURCE_KEY );
			}

			$file_lines = isset( $stored['lines'] ) && is_array( $stored['lines'] ) ? $stored['lines'] : array();
			$result     = ( new \Vakanssi\Modules\Import\Csv\CsvImportRunner() )->run_batch( $stored['rows'], $map, $publish, $cursor, $batch, $skip_existing, $file_lines );

			$ttl                     = self::ttl();
			$stored['cursor']        = $result['cursor'];
			$stored['map']           = $map;
			$stored['publish']       = $publish;
			$stored['skip_existing'] = $skip_existing;
			$stored['created']       = $created + $result['created'];
			$stored['skipped']       = $skipped + $result['skipped'];
			$stored['expires_at']    = time() + $ttl;
			set_transient( $key, $stored, $ttl );

			$args = array(
				'step'        => 'run',
				'csv_created' => (int) $stored['created'],
				'csv_skipped' => (int) $stored['skipped'],
			);
			if ( $result['done'] ) {
				$args['csv_done'] = '1';
				delete_transient( $key );
			} else {
				$args['_wpnonce'] = wp_create_nonce( self::CONTINUE_NONCE );
			}
		} finally {
			// redirect() below ends with exit; PHP does not run `finally` on
			// exit/die, so the lock must be released before it, not wrapped
			// around it -- otherwise every batch past the first would find
			// the lock still held and fail to acquire.
			delete_option( $this->lock_name() );
		}

		$this->redirect( $args );
	}

	/**
	 * Redirect back to the Tools ▸ Import tab with query args.
	 *
	 * @param array<string,string> $args Extra query args.
	 */
	private function redirect( array $args ) {
		wp_safe_redirect(
			add_query_arg(
				array_merge(
					array(
						'page' => 'vakanssi-tools',
						'tab'  => 'import',
					),
					$args
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Render the step-routing body, WITHOUT any page wrapper — the caller
	 * (Hiring → Tools → Import; see
	 * {@see \Vakanssi\Admin\Admin::render_tools_import()}) supplies the
	 * heading/card chrome.
	 *
	 * @return void
	 */
	public function render_body() {
		$this->guard();

		// The redirect after a batch that left rows to import (handle_run())
		// carries a CONTINUE_NONCE. Only a request with a valid one auto-submits
		// the next batch. A link without it, or with a forged one, still shows
		// the progress and a Continue import button, and waits for a click:
		// otherwise anyone could send an admin a link that runs an import batch
		// in their browser.
		$batch_nonce    = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$batch_nonce_ok = wp_verify_nonce( $batch_nonce, self::CONTINUE_NONCE );
		// Display state either way: which step to show, which fixed error
		// message (error_message() maps the code), and the progress counts.
		$step = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : '';
		if ( isset( $_GET['csv_error'] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $this->error_message( sanitize_key( wp_unslash( $_GET['csv_error'] ) ) ) ) . '</p></div>';
		}
		$done    = isset( $_GET['csv_done'] );
		$created = isset( $_GET['csv_created'] ) ? (int) $_GET['csv_created'] : 0;
		$skipped = isset( $_GET['csv_skipped'] ) ? (int) $_GET['csv_skipped'] : 0;

		if ( $done || 'run' === $step ) {
			$this->render_run_step( $done, $created, $skipped, (bool) $batch_nonce_ok );
		} elseif ( 'map' === $step ) {
			$this->render_map_step();
		} else {
			$this->render_upload_step();
		}
	}

	/**
	 * Map a csv_error code to a human-readable message.
	 *
	 * @param string $code Error code.
	 * @return string
	 */
	private function error_message( $code ) {
		$m = array(
			'no_file'       => __( 'No file was uploaded.', 'vakanssi' ),
			'upload_failed' => __( 'The upload failed. Please try again.', 'vakanssi' ),
			'not_uploaded'  => __( 'The upload was not valid.', 'vakanssi' ),
			'not_csv'       => __( 'Please upload a .csv file.', 'vakanssi' ),
			'empty'         => __( 'That file is empty.', 'vakanssi' ),
			'too_big'       => sprintf(
				/* translators: %s: the size limit, e.g. "5 MB". */
				__( 'That file is larger than the %s limit.', 'vakanssi' ),
				size_format( self::effective_limit() )
			),
			'not_text'      => __( 'That file is not a text CSV.', 'vakanssi' ),
			'parse_failed'  => __( 'The CSV could not be read. Check it has a header row and at least one data row.', 'vakanssi' ),
			'expired'       => __( 'Your upload expired. Please upload the file again.', 'vakanssi' ),
			'locked'        => __( 'Another import batch is already running. Please wait.', 'vakanssi' ),
		);
		return isset( $m[ $code ] ) ? $m[ $code ] : __( 'Something went wrong.', 'vakanssi' );
	}

	/**
	 * The upload form + template link.
	 */
	protected function render_upload_step() {
		$template_url = wp_nonce_url( add_query_arg( 'action', self::TEMPLATE_ACTION, admin_url( 'admin-post.php' ) ), self::TEMPLATE_ACTION );
		?>
		<p>
			<?php esc_html_e( 'Upload a CSV of jobs. Not sure of the format?', 'vakanssi' ); ?>
			<a href="<?php echo esc_url( $template_url ); ?>"><?php esc_html_e( 'Download the template', 'vakanssi' ); ?></a>
		</p>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::UPLOAD_ACTION ); ?>" />
			<?php wp_nonce_field( self::UPLOAD_ACTION ); ?>
			<input type="file" name="vakanssi_csv" accept=".csv" required />
			<?php submit_button( __( 'Upload & map columns', 'vakanssi' ) ); ?>
		</form>
		<?php
	}

	/**
	 * The column-mapping form + preview table.
	 */
	private function render_map_step() {
		$stored = get_transient( self::TRANSIENT_PREFIX . get_current_user_id() );
		if ( ! is_array( $stored ) || empty( $stored['rows'] ) ) {
			$this->render_upload_step();
			return;
		}
		$headers = $stored['headers'];
		$rows    = $stored['rows'];
		$auto    = \Vakanssi\Modules\Import\Csv\ColumnMap::auto_match( $headers );
		$fields  = \Vakanssi\Modules\Import\Csv\ColumnMap::fields();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::RUN_ACTION ); ?>" />
			<?php wp_nonce_field( self::RUN_ACTION ); ?>
			<h2><?php esc_html_e( 'Map your columns', 'vakanssi' ); ?></h2>
			<?php if ( ! empty( $stored['expires_at'] ) ) : ?>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: local date and time the upload expires. */
							__( 'This upload is kept until %s. After that you will need to upload the file again.', 'vakanssi' ),
							wp_date( vakanssi_datetime_format(), (int) $stored['expires_at'] )
						)
					);
					?>
				</p>
			<?php endif; ?>
			<table class="widefat striped"><thead><tr>
				<th><?php esc_html_e( 'CSV column', 'vakanssi' ); ?></th>
				<th><?php esc_html_e( 'Import as', 'vakanssi' ); ?></th>
			</tr></thead><tbody>
			<?php foreach ( $headers as $i => $header ) : ?>
				<tr>
					<td><strong><?php echo esc_html( $header ); ?></strong></td>
					<td>
						<select name="map[<?php echo (int) $i; ?>]">
							<option value=""><?php esc_html_e( 'Skip this column', 'vakanssi' ); ?></option>
							<?php foreach ( $fields as $key => $label ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>" <?php selected( isset( $auto[ $i ] ) ? $auto[ $i ] : '', $key ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody></table>

			<h2><?php esc_html_e( 'Preview', 'vakanssi' ); ?></h2>
			<table class="widefat striped"><thead><tr>
				<?php
				foreach ( $headers as $header ) :
					?>
					<th><?php echo esc_html( $header ); ?></th><?php endforeach; ?>
			</tr></thead><tbody>
			<?php foreach ( array_slice( $rows, 0, 10 ) as $row ) : ?>
				<tr>
				<?php
				foreach ( $row as $cell ) :
					?>
					<td><?php echo esc_html( $cell ); ?></td><?php endforeach; ?></tr>
			<?php endforeach; ?>
			</tbody></table>

			<p><label><input type="checkbox" name="publish" value="1" /> <?php esc_html_e( 'Publish jobs immediately (otherwise import as drafts)', 'vakanssi' ); ?></label></p>
			<p><label><input type="checkbox" name="skip_existing" value="1" checked="checked" /> <?php esc_html_e( 'Skip rows that match a job you already have (same title and location, or the same title when the row\'s location is missing or cannot be used)', 'vakanssi' ); ?></label></p>
			<?php
			$duplicates = $this->count_existing_matches( $rows, $auto );
			$sampled    = count( $rows ) > self::DUPLICATE_SAMPLE;
			if ( $duplicates > 0 ) :
				?>
				<div class="notice notice-warning inline"><p>
				<?php
				echo esc_html(
					$sampled
						? sprintf(
							/* translators: 1: number of matching rows found, 2: number of rows checked. */
							__( '%1$d of the first %2$d rows match jobs you already have; the rest of the file was not checked. Leave the skip box ticked to avoid creating duplicates.', 'vakanssi' ),
							$duplicates,
							self::DUPLICATE_SAMPLE
						)
						: sprintf(
							/* translators: %d: number of rows matching an existing job. */
							_n(
								'%d row matches a job you already have. Leave the skip box ticked to avoid creating a duplicate.',
								'%d rows match jobs you already have. Leave the skip box ticked to avoid creating duplicates.',
								$duplicates,
								'vakanssi'
							),
							$duplicates
						)
				);
				?>
				</p></div>
				<?php
			endif;
			?>
			<p class="description">
				<?php
				// Not "this will create N jobs": which rows become jobs depends on
				// the mapping still being chosen above, and CsvImportRunner skips
				// a row with no title, and (skip box ticked) a row matching any
				// job, including one an earlier row of this file just created.
				// A truncated file kept only the first max_rows rows, so its row
				// count is not the file's: say what is read instead, once.
				if ( ! empty( $stored['truncated'] ) ) {
					/* translators: %d: number of rows the importer reads (the import limit). */
					echo esc_html( sprintf( _n( 'The file is longer than the import limit, so only its first %d row is read.', 'The file is longer than the import limit, so only its first %d rows are read.', count( $rows ), 'vakanssi' ), count( $rows ) ) );
				} else {
					/* translators: %d: number of data rows in the uploaded file. */
					echo esc_html( sprintf( _n( 'The file has %d row.', 'The file has %d rows.', count( $rows ), 'vakanssi' ), count( $rows ) ) );
				}
				echo ' ' . esc_html__( 'Rows with no job title are skipped.', 'vakanssi' );
				echo ' ' . esc_html__( 'While the skip box is ticked, so is any row that matches a job you already have, including one created earlier in this file.', 'vakanssi' );
				?>
			</p>
			<?php submit_button( __( 'Import jobs', 'vakanssi' ) ); ?>
		</form>
		<?php
	}

	/**
	 * How many rows already match an existing job, using the auto-detected
	 * mapping (the operator has not confirmed one yet at this step).
	 *
	 * @param array<int,string[]> $rows Parsed data rows.
	 * @param array<int,string>   $map  Column index => field key.
	 * @return int
	 */
	private function count_existing_matches( array $rows, array $map ) {
		$writer = new \Vakanssi\Modules\Import\Csv\CsvJobWriter();
		$count  = 0;

		// Bounded: the preview must not run an unbounded query per row on a
		// large file. When the file is longer than this, the caller MUST say
		// the number is a sample — printing it as an absolute understated a
		// 2,000-row all-duplicate file as "200 rows match".
		foreach ( array_slice( $rows, 0, self::DUPLICATE_SAMPLE ) as $row ) {
			$out = \Vakanssi\Modules\Import\Csv\ColumnMap::apply( $row, $map );
			if ( $out['skip'] ) {
				continue;
			}
			if ( $writer->existing_job_id( $out['data']['title'], $out['data']['location'] ) > 0 ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * The run-progress view, or the completion summary.
	 *
	 * @param bool $done           Whether the import has finished.
	 * @param int  $created        Jobs created so far, from the batch redirect.
	 * @param int  $skipped        Rows skipped so far, from the batch redirect.
	 * @param bool $batch_nonce_ok Whether the batch redirect's CONTINUE_NONCE
	 *                             verified, so the next batch submits by itself.
	 */
	private function render_run_step( $done, $created, $skipped, $batch_nonce_ok ) {
		if ( $done ) {
			// Two sentences, so each count takes its own plural form.
			echo '<div class="notice notice-success"><p>' . esc_html(
				sprintf(
					/* translators: %d: number of jobs created. */
					_n( 'Import complete: %d job created.', 'Import complete: %d jobs created.', $created, 'vakanssi' ),
					$created
				) . ' ' . sprintf(
					/* translators: %d: number of CSV rows skipped. */
					_n( '%d row skipped.', '%d rows skipped.', $skipped, 'vakanssi' ),
					$skipped
				)
			) . '</p></div>';
			echo '<h2>' . esc_html__( 'Log', 'vakanssi' ) . '</h2><pre class="vakanssi-csv-log">' . esc_html( implode( "\n", ImportLog::tail( \Vakanssi\Modules\Import\Csv\CsvImportRunner::SOURCE_KEY, 200 ) ) ) . '</pre>';
			echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=vakanssi-tools&tab=import' ) ) . '">' . esc_html__( 'Import another file', 'vakanssi' ) . '</a></p>';
			return;
		}

		// Not done: show progress and the next batch's form. Its button is what
		// a visitor without JavaScript, or one who arrived by a link without the
		// batch nonce, clicks; after a real batch the script submits it instead.
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %d: number of jobs created so far. */
				_n( 'Importing… %d job created so far.', 'Importing… %d jobs created so far.', $created, 'vakanssi' ),
				$created
			)
		) . '</p>';
		?>
		<form id="vakanssi-csv-continue" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::RUN_ACTION ); ?>" />
			<?php wp_nonce_field( self::RUN_ACTION ); ?>
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Continue import', 'vakanssi' ); ?></button>
		</form>
		<?php
		if ( $batch_nonce_ok ) {
			ImportAssets::enqueue_auto_continue( 'vakanssi-csv-continue' );
		}
	}
}
