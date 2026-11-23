<?php
/**
 * Import admin screen.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import;

use Vakanssi\Admin\Admin;
use Vakanssi\Modules\Import\Sources\AbstractSource;
use Vakanssi\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Import" screen under the Vakanssi admin menu.
 *
 * Lists the detected competitor sources with their job/application counts and
 * drives the batched import through a nonce- and capability-gated
 * `admin-post` handler: each POST runs ONE batch and redirects back with the
 * refreshed progress, so the whole flow works without JavaScript. When
 * JavaScript is available, a tiny inline script resubmits the continue form
 * automatically until the import finishes. Renders with core admin classes
 * only — no extra stylesheet.
 */
final class ImportPage {

	/**
	 * Admin page slug.
	 */
	const SLUG = 'vakanssi-import';

	/**
	 * The admin-post action / nonce name for running a batch.
	 */
	const ACTION = 'vakanssi_import_run';

	/**
	 * Nonce action carried by the redirect after a batch. Only a request that
	 * carries it auto-submits the next batch; see {@see render_body()}.
	 */
	const CONTINUE_NONCE = 'vakanssi_import_continue';

	/**
	 * The `wp_ajax` action / nonce name for dismissing the migration notice.
	 */
	const DISMISS_ACTION = 'vakanssi_import_dismiss_notice';

	/**
	 * Per-user meta key recording that the migration notice was dismissed.
	 */
	const DISMISSED_META = 'vakanssi_import_notice_dismissed';

	/**
	 * Per-user meta key holding a Unix timestamp until which the migration
	 * notice stays quiet. Set by the setup wizard when the person saw the
	 * Import step and chose to skip it: nagging one click later is not help.
	 */
	const SNOOZED_META = 'vakanssi_import_notice_snoozed_until';

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ), 40 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_run' ) );
		add_action( 'admin_notices', array( $this, 'maybe_migration_notice' ) );
		add_action( 'wp_ajax_' . self::DISMISS_ACTION, array( $this, 'ajax_dismiss_notice' ) );
		( new LegacyFilesPage() )->register();
	}

	/**
	 * Register the Import screen — always parent-less (no sidebar item).
	 *
	 * Import is a one-time migration task, not a daily destination: a permanent
	 * sidebar slot next to the recurring Hiring screens over-weights something
	 * you run once, if ever. So it is deliberately surfaced as a contextual,
	 * dismissible admin notice (see {@see maybe_migration_notice()}) rather than
	 * as primary navigation. The page itself is still registered with no menu
	 * parent — hidden from the sidebar but reachable by URL — so the setup
	 * wizard's and the notice's "open the importer" links never 404.
	 *
	 * The parent slug is an empty string, NOT `null`. `add_submenu_page()` runs it
	 * through `plugin_basename()` → `wp_normalize_path()`, which only casts its
	 * argument to string as of WordPress 7.0. Before that (6.6 is our declared
	 * minimum) a `null` parent therefore raises two PHP 8.1+ deprecations on every
	 * wp-admin page load, site-wide, since `admin_menu` fires everywhere. An empty
	 * string registers the page identically — hidden, still reachable by URL.
	 *
	 * @return void
	 */
	public function menu() {
		$hook = add_submenu_page(
			'',
			__( 'Import', 'vakanssi' ),
			__( 'Import', 'vakanssi' ),
			Capabilities::MANAGE_SETTINGS,
			self::SLUG,
			array( $this, 'render' )
		);

		if ( $hook ) {
			add_action( 'load-' . $hook, array( $this, 'set_page_title' ) );
		}
	}

	/**
	 * Give the screen its admin page title.
	 *
	 * `get_admin_page_title()` resolves a title by walking `$menu` / `$submenu`
	 * for the page's parent. A parent-less page has no parent to walk, so it
	 * leaves the `$title` global null — which renders a blank browser tab title
	 * and makes `admin-header.php` call `strip_tags( null )`, a PHP 8.1+
	 * deprecation on every load of this screen. Setting the global on the
	 * screen's `load-` hook (which core fires before it includes
	 * `admin-header.php`) fixes both.
	 *
	 * @return void
	 */
	public function set_page_title() {
		// Overriding the `$title` global is the documented contract for an admin
		// screen title — `wp-admin/admin-header.php` reads exactly this global, and
		// `get_admin_page_title()` writes it the same way for pages that HAVE a
		// parent. There is no filter to use instead: admin-header.php runs
		// `strip_tags( $title )` before any title filter fires.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- admin-header.php reads the $title global and runs strip_tags() on it before the admin_title filter; this parent-less screen has no menu entry for get_admin_page_title() to take it from.
		$GLOBALS['title'] = __( 'Import', 'vakanssi' );
	}

	/**
	 * Whether there is data from a supported plugin to import. Reused by the
	 * migration notice as its "is there anything to migrate" predicate. Kept
	 * cheap (three indexed COUNT queries) since it runs on every admin page load.
	 *
	 * @return bool
	 */
	public function should_show_in_menu() {
		return array() !== SourceRegistry::detect_all();
	}

	/**
	 * Whether the migration notice should render for the current user: they can
	 * manage settings, haven't dismissed it, and there is importable data. The
	 * screen check (Hiring-screen-only, and not the importer itself) lives in
	 * {@see maybe_migration_notice()} since it needs a `WP_Screen` context this
	 * predicate deliberately avoids so it stays unit-testable.
	 *
	 * @return bool
	 */
	public function should_show_notice() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return false;
		}

		if ( get_user_meta( get_current_user_id(), self::DISMISSED_META, true ) ) {
			return false;
		}

		$snoozed_until = (int) get_user_meta( get_current_user_id(), self::SNOOZED_META, true );
		if ( $snoozed_until > time() ) {
			return false;
		}

		return $this->should_show_in_menu();
	}

	/**
	 * Keep the migration notice quiet for a user for a while.
	 *
	 * @param int $user_id  User.
	 * @param int $duration Seconds from now.
	 * @return void
	 */
	public static function snooze_notice( $user_id, $duration ) {
		update_user_meta( (int) $user_id, self::SNOOZED_META, time() + max( 0, (int) $duration ) );
	}

	/**
	 * Render the dismissible "you have data you can migrate" notice, but only on
	 * a Vakanssi Hiring screen (so it never nags on unrelated admin pages) and
	 * never where the importer itself is already visible — the standalone
	 * hidden page (self::SLUG) or the Tools ▸ Import tab, which hosts the same
	 * migration UI inline (see {@see \Vakanssi\Admin\Admin::render_tools_import()}).
	 *
	 * @return void
	 */
	public function maybe_migration_notice() {
		$screen = get_current_screen();
		if ( ! $screen instanceof \WP_Screen ) {
			return;
		}

		$screen_id = (string) $screen->id;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only tab check, not a state change.
		$on_tools_import_tab = false !== strpos( $screen_id, Admin::MENU_SLUG . '-tools' )
			&& isset( $_GET['tab'] ) && 'import' === $_GET['tab'];
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		// A Hiring screen, but not a screen that already shows the importer
		// (whose id also contains the Hiring slug) — checking those first
		// short-circuits that case.
		if ( false !== strpos( $screen_id, self::SLUG ) || $on_tools_import_tab || false === strpos( $screen_id, Admin::MENU_SLUG ) ) {
			return;
		}

		if ( ! $this->should_show_notice() ) {
			return;
		}

		$this->render_migration_notice();
	}

	/**
	 * Notice markup: what was found + a link to the importer + a per-user
	 * dismissal that persists via AJAX.
	 *
	 * @return void
	 */
	private function render_migration_notice() {
		$sources = SourceRegistry::detect_all();
		if ( array() === $sources ) {
			return;
		}

		$jobs   = 0;
		$apps   = 0;
		$labels = array();
		foreach ( $sources as $source ) {
			$jobs    += (int) $source['jobs'];
			$apps    += (int) $source['applications'];
			$labels[] = $source['label'];
		}

		$jobs_phrase = sprintf(
			/* translators: %s: number of jobs. */
			_n( '%s job', '%s jobs', $jobs, 'vakanssi' ),
			number_format_i18n( $jobs )
		);
		$apps_phrase = sprintf(
			/* translators: %s: number of applications. */
			_n( '%s application', '%s applications', $apps, 'vakanssi' ),
			number_format_i18n( $apps )
		);

		$import_url = admin_url( 'admin.php?page=vakanssi-tools&tab=import' );
		$nonce      = wp_create_nonce( self::DISMISS_ACTION );
		?>
		<div class="notice notice-info is-dismissible" id="vakanssi-import-notice">
			<p>
				<?php
				printf(
					/* translators: 1: job count phrase (e.g. "12 jobs"), 2: application count phrase (e.g. "40 applications"), 3: source plugin name(s). */
					esc_html__( 'We found %1$s and %2$s from %3$s you can import into Vakanssi.', 'vakanssi' ),
					esc_html( $jobs_phrase ),
					esc_html( $apps_phrase ),
					esc_html( implode( ', ', $labels ) )
				);
				?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $import_url ); ?>"><?php esc_html_e( 'Import them', 'vakanssi' ); ?> &rarr;</a>
			</p>
		</div>
		<?php
		$dismiss_js = VAKANSSI_PLUGIN_DIR . 'assets/js/import-notice-dismiss.js';
		if ( file_exists( $dismiss_js ) ) {
			wp_enqueue_script(
				'vakanssi-import-notice-dismiss',
				VAKANSSI_PLUGIN_URL . 'assets/js/import-notice-dismiss.js',
				array(),
				(string) filemtime( $dismiss_js ),
				true
			);
			wp_localize_script(
				'vakanssi-import-notice-dismiss',
				'vakanssiImportNotice',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'action'  => self::DISMISS_ACTION,
					'nonce'   => $nonce,
				)
			);
		}
	}

	/**
	 * Persist the migration-notice dismissal for the current user.
	 *
	 * @return void
	 */
	public function dismiss_for_current_user() {
		update_user_meta( get_current_user_id(), self::DISMISSED_META, 1 );
	}

	/**
	 * AJAX handler for dismissing the migration notice.
	 *
	 * @return void
	 */
	public function ajax_dismiss_notice() {
		check_ajax_referer( self::DISMISS_ACTION );

		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do that.', 'vakanssi' ) ), 403 );
		}

		$this->dismiss_for_current_user();

		wp_send_json_success();
	}

	/**
	 * Render the standalone screen (wrap + heading around {@see render_body()}).
	 *
	 * Import keeps this hidden, parent-less page (see {@see menu()}) alongside
	 * its new home in Hiring → Tools → Import, so a bookmark or external link to
	 * `?page=vakanssi-import` keeps working rather than 404ing.
	 *
	 * @return void
	 */
	public function render() {
		$this->guard();
		?>
		<div class="wrap vakanssi-wrap">
			<h1><?php esc_html_e( 'Import', 'vakanssi' ); ?></h1>
			<?php $this->render_body(); ?>
		</div>
		<?php
	}

	/**
	 * Render the body, WITHOUT any page wrapper — used both by the standalone
	 * {@see render()} and by Hiring → Tools → Import (see
	 * {@see \Vakanssi\Admin\Admin::render_tools_import()}), which supplies its
	 * own card chrome.
	 *
	 * @return void
	 */
	public function render_body() {
		// The redirect after a batch (handle_run()) carries a CONTINUE_NONCE.
		// Only a request with a valid one auto-submits the next batch. A link
		// without it, or with a forged one, still shows the progress and the
		// Continue import button, and waits for a click: otherwise anyone could
		// send an admin a link that runs an import batch in their browser.
		$batch_nonce    = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$batch_nonce_ok = wp_verify_nonce( $batch_nonce, self::CONTINUE_NONCE );
		$just_ran       = $batch_nonce_ok && isset( $_GET['vakanssi_batch'] );
		// Display state either way: which source the batch ran, and which
		// fixed error message to show (error_message() maps the code).
		$active = isset( $_GET['source'] ) ? sanitize_key( wp_unslash( $_GET['source'] ) ) : '';
		$error  = isset( $_GET['import_error'] ) ? sanitize_key( wp_unslash( $_GET['import_error'] ) ) : '';

		$sources = SourceRegistry::detect_all();
		$runner  = new ImportRunner();
		// A finished import whose old plugin still has its uploads folder keeps
		// its cleanup here even when the old jobs are trashed, which hides the
		// source from detection.
		$review = ( new LegacyFiles() )->review_sources();
		?>
		<p class="description"><?php esc_html_e( 'Bring jobs and applications over from another hiring plugin. Imports run in small batches, can be re-run safely, and never modify or delete the source data.', 'vakanssi' ); ?></p>

		<?php if ( '' !== $error ) : ?>
			<div class="notice notice-error is-dismissible"><p><?php echo esc_html( $this->error_message( $error ) ); ?></p></div>
		<?php endif; ?>

		<?php if ( array() === $sources && array() === $review ) : ?>
			<div class="notice notice-info inline">
				<p><strong><?php esc_html_e( 'Nothing to import right now.', 'vakanssi' ); ?></strong></p>
				<p><?php esc_html_e( 'Vakanssi imports jobs from HireZoot (formerly WP Job Openings), Simple Job Board, and WP Job Manager, and candidate applications from HireZoot and Simple Job Board. When it finds data from one of them, a prompt appears on your Hiring screens with a link here; otherwise there is nothing to do here.', 'vakanssi' ); ?></p>
				<p><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::MENU_SLUG ) ); ?>"><?php esc_html_e( 'Back to Hiring', 'vakanssi' ); ?></a></p>
			</div>
		<?php elseif ( array() !== $sources ) : ?>
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Source', 'vakanssi' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Jobs', 'vakanssi' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Applications', 'vakanssi' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Progress', 'vakanssi' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Action', 'vakanssi' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $sources as $source ) : ?>
						<?php $state = $runner->state( $source['key'] ); ?>
						<tr>
							<td><strong><?php echo esc_html( $source['label'] ); ?></strong></td>
							<td><?php echo esc_html( (string) (int) $source['jobs'] ); ?></td>
							<td><?php echo esc_html( (string) (int) $source['applications'] ); ?></td>
							<td><?php echo esc_html( $this->progress_text( $state ) ); ?></td>
							<td><?php $this->run_form( $source['key'], $state ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<?php foreach ( $sources as $source ) : ?>
				<?php
				$state = $runner->state( $source['key'] );
				// Skipped mid-import for the same reason as unsupported_notice().
				if ( ! $just_ran ) {
					$this->retention_notice( $source, $state );
				}
				$this->source_details( $source, $state );
				?>
			<?php endforeach; ?>

			<?php $this->auto_continue( $just_ran, $active, $runner ); ?>
		<?php endif; ?>

		<?php
		if ( ! $just_ran && array() !== $review ) {
			( new LegacyFilesPage() )->render( array_column( $sources, 'key' ) );
		}
		?>

		<?php
		// Skip the (uncached, full-column) unsupported scan during the
		// auto-continue batch loop — it re-renders every ~300ms and the
		// notice never changes mid-import.
		if ( ! $just_ran ) {
			$this->unsupported_notice();
		}
		?>
		<?php
	}

	/**
	 * Warn before an import that some applications will be anonymized at the
	 * next daily clean-up after it. Imported applications keep their original
	 * date and get the no-consent window from it (retention_until_from()), so
	 * any older than that window are already past their deadline. Counts only
	 * applications after the import cursor. Shown only while the Privacy
	 * module's purge runs on this site and the import has not finished.
	 *
	 * @param array<string, mixed> $source Detected-source summary.
	 * @param array<string, mixed> $state  Import state (may be empty).
	 * @return void
	 */
	private function retention_notice( array $source, array $state ) {
		if ( ( array() !== $state && 'done' === $state['phase'] ) || ! vakanssi_module_active( 'privacy' ) ) {
			return;
		}

		// Only sources whose import applies this retention rule answer, and
		// only for the applications the import has not reached yet.
		$object = SourceRegistry::get( (string) $source['key'] );
		$after  = isset( $state['apps_cursor'] ) ? (int) $state['apps_cursor'] : 0;
		$count  = $object && method_exists( $object, 'applications_past_retention' ) ? (int) $object->applications_past_retention( $after ) : 0;
		if ( $count <= 0 ) {
			return;
		}

		$months = AbstractSource::import_retention_months();
		$period = sprintf(
			/* translators: %s: number of months. */
			_n( '%s month', '%s months', $months, 'vakanssi' ),
			number_format_i18n( $months )
		);
		$url = admin_url( 'admin.php?page=' . Admin::MENU_SLUG . '-settings&tab=general#card-retention' );
		?>
		<div class="notice notice-warning inline vakanssi-import-retention-notice">
			<p>
				<strong>
				<?php
				printf(
					esc_html(
						/* translators: 1: number of applications, 2: source plugin name. */
						_n( '%1$s application from %2$s will be anonymized at the next daily clean-up after the import', '%1$s applications from %2$s will be anonymized at the next daily clean-up after the import', $count, 'vakanssi' )
					),
					esc_html( number_format_i18n( $count ) ),
					esc_html( (string) $source['label'] )
				);
				?>
				</strong><br />
				<?php
				printf(
					esc_html(
						/* translators: %s: retention period (e.g. "6 months"). */
						_n( 'It is older than this site\'s retention period of %s. Imported applications keep their original dates, and the period counts from them. To keep it longer, raise the retention period before you import.', 'They are older than this site\'s retention period of %s. Imported applications keep their original dates, and the period counts from them. To keep them longer, raise the retention period before you import.', $count, 'vakanssi' )
					),
					esc_html( $period )
				);
				?>
			</p>
			<p><a href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Change the retention period', 'vakanssi' ); ?></a></p>
		</div>
		<?php
	}

	/**
	 * Notice for job-shaped data from a plugin Vakanssi can't import yet, so
	 * an unsupported-plugin user isn't left thinking the importer is broken.
	 *
	 * @return void
	 */
	private function unsupported_notice() {
		$unsupported = SourceRegistry::detect_unsupported();
		if ( array() === $unsupported ) {
			return;
		}

		$names = array();
		foreach ( $unsupported as $item ) {
			$names[] = sprintf(
				/* translators: 1: plugin name or post type, 2: number of entries. */
				_n( '%1$s (%2$s entry)', '%1$s (%2$s entries)', (int) $item['jobs'], 'vakanssi' ),
				$item['label'],
				number_format_i18n( (int) $item['jobs'] )
			);
		}
		?>
		<div class="notice notice-info inline" style="margin-top:1.5em;">
			<p>
				<strong><?php esc_html_e( 'Found data we don’t import yet', 'vakanssi' ); ?></strong><br />
				<?php
				printf(
					/* translators: %s: comma-separated list of unsupported sources. */
					esc_html__( 'This site also has hiring data Vakanssi doesn’t have an importer for: %s. We can’t bring it across automatically yet. Tell us which plugin it is and we’ll look at adding support.', 'vakanssi' ),
					esc_html( implode( ', ', $names ) )
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Handle the "run one batch" submission, then redirect back with progress.
	 *
	 * @return void
	 */
	public function handle_run() {
		$this->guard();
		check_admin_referer( self::ACTION );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer above.
		$source_key = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '';

		$result = ( new ImportRunner() )->run_batch( $source_key );

		$args = array(
			'page'   => 'vakanssi-tools',
			'tab'    => 'import',
			'source' => $source_key,
		);
		if ( is_wp_error( $result ) ) {
			$args['import_error'] = $result->get_error_code();
		} else {
			$args['vakanssi_batch'] = '1';
			$args['_wpnonce']       = wp_create_nonce( self::CONTINUE_NONCE );
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Map an `import_error` code onto a message that tells the user what to do.
	 *
	 * The codes come from {@see ImportRunner::run_batch()} via the redirect in
	 * {@see handle_run()}. `vakanssi_import_locked` needs its own wording: PHP
	 * does not run `finally` when a batch dies on `max_execution_time`, so the
	 * per-source lock stays held until it goes stale (five minutes). A user
	 * whose batch just timed out was previously told to "try again", which does
	 * nothing until then — on a slow shared host, exactly the wrong advice at
	 * exactly the wrong moment. Mirrors CsvImportPage::error_message().
	 *
	 * @param string $code Error code.
	 * @return string
	 */
	private function error_message( $code ) {
		$messages = array(
			'vakanssi_import_locked'          => __( 'Another import batch is already running; it continues where this one would have started. Wait a few moments, then continue the import.', 'vakanssi' ),
			'vakanssi_import_cleanup_running' => __( 'Old CV files are being cleaned up. Try again in a minute.', 'vakanssi' ),
			'vakanssi_import_unknown_source'  => __( 'That import source is no longer available.', 'vakanssi' ),
			'vakanssi_import_map_save_failed' => __( "The last batch's progress could not be saved, so nothing from it was imported. Your data is safe and nothing was duplicated. Please try again.", 'vakanssi' ),
		);

		return isset( $messages[ $code ] )
			? $messages[ $code ]
			: __( 'The import could not run. Please try again.', 'vakanssi' );
	}

	/**
	 * Capability guard.
	 *
	 * @return void
	 */
	private function guard() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to run imports.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Human progress summary for a source's state.
	 *
	 * @param array<string, mixed> $state Import state (may be empty).
	 * @return string
	 */
	private function progress_text( array $state ) {
		if ( array() === $state ) {
			return __( 'Not imported yet', 'vakanssi' );
		}

		return sprintf(
			/* translators: 1: processed jobs, 2: total jobs, 3: processed applications, 4: total applications. */
			__( '%1$d of %2$d jobs · %3$d of %4$d applications', 'vakanssi' ),
			(int) $state['jobs_done'],
			(int) $state['jobs_total'],
			(int) $state['apps_done'],
			(int) $state['apps_total']
		);
	}

	/**
	 * The one-batch run form for a source.
	 *
	 * @param string               $source_key Source key.
	 * @param array<string, mixed> $state      Import state (may be empty).
	 * @return void
	 */
	private function run_form( $source_key, array $state ) {
		if ( array() === $state ) {
			$label = __( 'Import', 'vakanssi' );
		} elseif ( 'done' === $state['phase'] ) {
			$label = __( 'Run again', 'vakanssi' );
		} else {
			$label = __( 'Continue import', 'vakanssi' );
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="<?php echo esc_attr( 'vakanssi-import-run-' . $source_key ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
			<input type="hidden" name="source" value="<?php echo esc_attr( $source_key ); ?>" />
			<?php wp_nonce_field( self::ACTION ); ?>
			<button type="submit" class="button button-primary"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * Per-source detail block: finished notice + the last 50 log lines.
	 *
	 * @param array<string, mixed> $source Detected-source summary.
	 * @param array<string, mixed> $state  Import state (may be empty).
	 * @return void
	 */
	private function source_details( array $source, array $state ) {
		if ( array() === $state ) {
			return;
		}

		if ( 'done' === $state['phase'] ) {
			$this->finish_note( (string) $source['key'], (string) $source['label'] );
		}

		$lines = ImportLog::tail( $source['key'], 50 );
		if ( array() === $lines ) {
			return;
		}
		?>
		<h2><?php echo esc_html( sprintf( /* translators: %s: source plugin name. */ __( 'Import log: %s', 'vakanssi' ), $source['label'] ) ); ?></h2>
		<pre class="widefat" style="max-height:20em;overflow:auto;padding:8px 12px;"><?php echo esc_html( implode( "\n", $lines ) ); ?></pre>
		<?php
	}

	/**
	 * The "Import finished" note. While the old plugin still keeps CV files in
	 * its uploads folder, it says so instead of "you can deactivate":
	 * deactivating leaves those files where they are.
	 *
	 * @param string $source_key Source key.
	 * @param string $label      Source plugin name.
	 * @return void
	 */
	private function finish_note( $source_key, $label ) {
		$files = new LegacyFiles();
		if ( array() === $files->folders( $source_key ) ) {
			$class = 'notice-success';
			/* translators: %s: source plugin name. */
			$text = sprintf( __( 'Import finished. Source data was not modified. You can now deactivate %s.', 'vakanssi' ), $label );
		} else {
			$count = $files->quick_count( $source_key );
			$class = $count['count'] > 0 ? 'notice-warning' : 'notice-success';
			$text  = $count['count'] > 0
				? sprintf(
					/* translators: 1: source plugin name, 2: number of files. */
					_n( 'Import finished. %1$s still keeps %2$s CV file in its uploads folder, which your web server may serve to anyone with the link. Delete it below before you deactivate %1$s.', 'Import finished. %1$s still keeps %2$s CV files in its uploads folder, which your web server may serve to anyone with the link. Delete them below before you deactivate %1$s.', $count['count'], 'vakanssi' ),
					$label,
					LegacyFiles::count_label( $count )
				)
				: __( 'Import finished.', 'vakanssi' ) . ' ' . LegacyFilesPage::clean_message( $label );
		}

		printf( '<div class="notice %s inline"><p>%s</p></div>', esc_attr( $class ), esc_html( $text ) );
	}

	/**
	 * Auto-continue the active import when JavaScript is available: after a
	 * batch redirect, resubmit that source's form after a short pause. The
	 * no-JS flow keeps working — the admin just clicks "Continue import".
	 *
	 * @param bool         $just_ran Whether this request follows a batch redirect
	 *                               whose CONTINUE_NONCE verified.
	 * @param string       $active   The source key that just ran.
	 * @param ImportRunner $runner   Runner (for the current state).
	 * @return void
	 */
	private function auto_continue( $just_ran, $active, ImportRunner $runner ) {
		if ( ! $just_ran || '' === $active ) {
			return;
		}

		$state = $runner->state( $active );
		if ( array() === $state || 'done' === $state['phase'] ) {
			return;
		}
		ImportAssets::enqueue_auto_continue( 'vakanssi-import-run-' . $active );
	}
}
