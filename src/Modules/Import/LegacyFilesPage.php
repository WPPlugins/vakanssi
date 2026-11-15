<?php
/**
 * Screens and actions for the old plugin's CV files.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import;

use Vakanssi\Admin\Admin;
use Vakanssi\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The block on Tools > Import that deletes an old plugin's CV files
 * ({@see LegacyFiles}), its confirmation, the reminder on Vakanssi screens
 * and the Site Health result.
 *
 * Each delete starts from one POST carrying that group's own nonce. Every
 * batch runs under the import's per-source lock ({@see ImportLock}), re-checks
 * that the import is done and has nothing left to import, and returns to the
 * screen; the screen resubmits the next batch only when the redirect carries a
 * continue nonce bound to that group and source, as the import does.
 */
final class LegacyFilesPage {

	/**
	 * Admin-post action of a delete batch.
	 */
	const ACTION = 'vakanssi_legacy_files';

	/**
	 * Admin-post action of "Remind me in 7 days".
	 */
	const SNOOZE_ACTION = 'vakanssi_legacy_files_snooze';

	/**
	 * User meta: blog id => time until which the reminder is hidden.
	 */
	const SNOOZE_META = 'vakanssi_legacy_files_snoozed';

	/**
	 * How long the reminder stays hidden.
	 */
	const SNOOZE_SECONDS = 7 * DAY_IN_SECONDS;

	/**
	 * Option prefix (plus the source key) holding a running delete: its group,
	 * cursor and running counts.
	 */
	const RUN_PREFIX = 'vakanssi_import_cleanup_';

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_delete' ) );
		add_action( 'admin_post_' . self::SNOOZE_ACTION, array( $this, 'handle_snooze' ) );
		add_action( 'admin_notices', array( $this, 'maybe_notice' ) );
		add_filter( 'site_status_tests', array( $this, 'add_test' ) );
	}

	/**
	 * Nonce action of one group's delete for one source.
	 *
	 * @param string $group      Group.
	 * @param string $source_key Source key.
	 * @return string
	 */
	public static function nonce_action( $group, $source_key ) {
		return self::ACTION . '_' . $group . '_' . $source_key;
	}

	/**
	 * Nonce action that lets the screen resubmit the next batch.
	 *
	 * @param string $group      Group.
	 * @param string $source_key Source key.
	 * @return string
	 */
	public static function continue_action( $group, $source_key ) {
		return self::ACTION . '_continue_' . $group . '_' . $source_key;
	}

	/**
	 * Whether the current user may delete the files. These are another
	 * plugin's files, so managing Vakanssi is not enough: the HR role has
	 * MANAGE_SETTINGS but not manage_options.
	 *
	 * @return bool
	 */
	public static function can_delete() {
		return current_user_can( Capabilities::MANAGE_SETTINGS ) && current_user_can( 'manage_options' );
	}

	/**
	 * Run one delete batch, then return to Tools > Import.
	 *
	 * @return void
	 */
	public function handle_delete() {
		// Read before the nonce check because they name the nonce action; both
		// are only compared against fixed values until it passes.
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- read before check_admin_referer() below because they name its nonce action; sanitize_key() here, then compared with fixed values only.
		$group      = isset( $_POST['group'] ) ? sanitize_key( wp_unslash( $_POST['group'] ) ) : '';
		$source_key = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( ! in_array( $group, array( LegacyFiles::GROUP_COPIED, LegacyFiles::GROUP_UNCOPIED ), true ) ) {
			wp_die( esc_html__( 'Unknown request.', 'vakanssi' ), '', array( 'response' => 400 ) );
		}

		check_admin_referer( self::nonce_action( $group, $source_key ) );
		if ( ! self::can_delete() ) {
			wp_die( esc_html__( 'You do not have permission to delete these files.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		$start   = ! empty( $_POST['start'] );
		$confirm = isset( $_POST['confirm'] ) ? sanitize_key( wp_unslash( $_POST['confirm'] ) ) : '';
		$args    = array(
			'page'          => Admin::MENU_SLUG . '-tools',
			'tab'           => 'import',
			'legacy_source' => $source_key,
		);

		$confirmed = null;
		$checked   = null;
		if ( $start && LegacyFiles::GROUP_UNCOPIED === $group ) {
			// Files with no copy are deleted only from the confirmation, and
			// only the set it listed: the posted fingerprint must match the
			// list this user's confirmation finished checking.
			$fingerprint = isset( $_POST['fp'] ) ? sanitize_text_field( wp_unslash( $_POST['fp'] ) ) : '';
			$checked     = get_option( self::confirm_store( $source_key ) );
			if ( 'delete' !== $confirm || '' === $fingerprint || ! is_array( $checked ) || empty( $checked['done'] ) || ! is_array( $checked['uncopied'] ) || ! hash_equals( LegacyFiles::set_fingerprint( $checked['uncopied'] ), $fingerprint ) ) {
				$args['legacy_confirm'] = $source_key;
				$this->redirect( $args );
				return;
			}
			$confirmed = $checked['uncopied'];
		}

		$outcome = $this->run( $source_key, $group, $start, $confirmed );
		// The run holds the confirmed list now, so this user's check is done
		// with; one another tab has started since is kept.
		if ( null !== $confirmed && ! isset( $outcome['error'] ) ) {
			$store = self::confirm_store( $source_key );
			wp_cache_delete( $store, 'options' );
			if ( get_option( $store ) === $checked ) {
				delete_option( $store );
			}
		}
		if ( isset( $outcome['error'] ) ) {
			$args['legacy_error'] = $outcome['error'];
		} elseif ( empty( $outcome['done'] ) ) {
			$args['legacy_continue'] = $group;
			$args['legacy_nonce']    = wp_create_nonce( self::continue_action( $group, $source_key ) );
		} else {
			$args['legacy_done'] = $group;
			$args['deleted']     = (int) $outcome['deleted'];
			$args['kept']        = (int) $outcome['kept'];
		}

		$this->redirect( $args );
	}

	/**
	 * One batch under the lock. The lock is released before returning, so a
	 * redirect's exit() can never leave it held.
	 *
	 * @param string                     $source_key Source key.
	 * @param string                     $group      Group.
	 * @param bool                       $start      Start a new run (else continue the stored one).
	 * @param array<string, string>|null $confirmed Uncopied start only: the
	 *                                              confirmed paths and hashes.
	 * @return array<string, mixed> `error`, or `done`, `deleted`, `kept`.
	 */
	private function run( $source_key, $group, $start, $confirmed = null ) {
		$source = SourceRegistry::get( $source_key );
		if ( null === $source || ! method_exists( $source, 'legacy_upload_dirs' ) ) {
			return array( 'error' => 'unknown_source' );
		}

		$run = get_option( self::RUN_PREFIX . $source_key );
		if ( ! $start && ( ! is_array( $run ) || ! isset( $run['group'] ) || $group !== $run['group'] ) ) {
			return array( 'error' => 'nothing_to_continue' );
		}
		// An uncopied run deletes only what was confirmed; without that set
		// there is nothing it may delete.
		if ( LegacyFiles::GROUP_UNCOPIED === $group && ! is_array( $start ? $confirmed : ( isset( $run['confirmed'] ) ? $run['confirmed'] : null ) ) ) {
			delete_option( self::RUN_PREFIX . $source_key );
			return array( 'error' => 'nothing_to_continue' );
		}

		if ( ! ImportLock::acquire( $source_key, ImportLock::HOLDER_CLEANUP ) ) {
			return array( 'error' => 'locked' );
		}

		try {
			$blocker = LegacyFiles::blocker( $source_key );
			if ( '' !== $blocker ) {
				delete_option( self::RUN_PREFIX . $source_key );
				LegacyFiles::forget( $source_key );
				return array( 'error' => $blocker );
			}

			if ( $start || ! is_array( $run ) ) {
				$run = array(
					'group'     => $group,
					'cursor'    => '',
					'deleted'   => 0,
					'kept'      => 0,
					'confirmed' => $confirmed,
				);
			}

			$batch = ( new LegacyFiles() )->delete_batch( $source_key, $group, (string) $run['cursor'], LegacyFiles::BATCH_SIZE, LegacyFiles::GROUP_UNCOPIED === $group ? $run['confirmed'] : null );
			// The count after every batch; the summary only once the run ends,
			// so a run never rebuilds it batch by batch.
			LegacyFiles::forget( $source_key, $batch['done'] );

			$run['cursor']   = $batch['cursor'];
			$run['deleted'] += $batch['deleted'];
			$run['kept']    += $batch['kept'];
			$run['time']     = time();
			unset( $run['summary_dropped'] );
			$this->log( $source_key, $group, $batch );

			// The user's confirmation check is dropped by handle_delete(),
			// and only if no other tab has replaced it.
			if ( $batch['done'] ) {
				delete_option( self::RUN_PREFIX . $source_key );
			} else {
				update_option( self::RUN_PREFIX . $source_key, $run, false );
			}

			return array(
				'done'    => $batch['done'],
				'deleted' => (int) $run['deleted'],
				'kept'    => (int) $run['kept'],
			);
		} finally {
			ImportLock::release( $source_key );
		}
	}

	/**
	 * One count line in the source's import log per batch that did anything.
	 * Paths are not logged: the log keeps 500 lines.
	 *
	 * @param string               $source_key Source key.
	 * @param string               $group      Group.
	 * @param array<string, mixed> $batch      Batch result.
	 * @return void
	 */
	private function log( $source_key, $group, array $batch ) {
		if ( 0 === $batch['deleted'] + $batch['kept'] ) {
			return;
		}

		$log = new ImportLog( $source_key );
		$log->add(
			sprintf(
				LegacyFiles::GROUP_COPIED === $group
					/* translators: 1: number of files deleted, 2: number of files that could not be deleted. */
					? __( 'Old CV files with a copy in Vakanssi: %1$d deleted, %2$d could not be deleted.', 'vakanssi' )
					/* translators: 1: number of files deleted, 2: number of files that could not be deleted. */
					: __( 'Old CV files with no copy in Vakanssi: %1$d deleted, %2$d could not be deleted.', 'vakanssi' ),
				(int) $batch['deleted'],
				(int) $batch['kept']
			)
		);
		$log->flush();
	}

	/**
	 * Redirect and stop.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return void
	 */
	private function redirect( array $args ) {
		$anchor = '#vakanssi-legacy-files-' . sanitize_key( (string) $args['legacy_source'] );
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) . $anchor );
		exit;
	}

	/**
	 * Render the cleanup for every source that needs one, on Tools > Import.
	 *
	 * @param array<int, string> $detected Keys of the sources shown in the
	 *                                     import table above (their finish
	 *                                     note already says the folder is clean).
	 * @return void
	 */
	public function render( array $detected ) {
		$confirm  = self::view_arg( 'legacy_confirm' );
		$active   = self::view_arg( 'legacy_source' );
		$continue = '' !== self::view_arg( 'legacy_continue' );

		$files   = new LegacyFiles();
		$sources = $files->review_sources();
		// While a delete runs, show its progress only: no summary is sorted
		// between batches.
		if ( $continue && isset( $sources[ $active ] ) && is_array( get_option( self::RUN_PREFIX . $active ) ) ) {
			$this->render_result( $active );
			return;
		}
		self::drop_stale_checks( array_keys( $sources ) );
		foreach ( $sources as $key => $source ) {
			// A run left behind (its tab closed mid-run) deleted files the
			// saved summary still counts: forget it once, here. Only a run
			// with no batch for ImportLock::STALE_AFTER, and only under the
			// lock: a live run is never locked or written by a visit (its
			// next batch would be refused, or its progress rolled back), and
			// it drops the summary itself when it ends.
			$run = get_option( self::RUN_PREFIX . $key );
			if ( self::abandoned( $run ) && ImportLock::acquire( $key, ImportLock::HOLDER_CLEANUP ) ) {
				try {
					wp_cache_delete( self::RUN_PREFIX . $key, 'options' );
					$run = get_option( self::RUN_PREFIX . $key );
					if ( self::abandoned( $run ) ) {
						LegacyFiles::forget( $key );
						$run['summary_dropped'] = true;
						update_option( self::RUN_PREFIX . $key, $run, false );
					}
				} finally {
					ImportLock::release( $key );
				}
			}
			if ( $key === $active ) {
				$this->render_result( $key );
			}
			if ( $key === $confirm && self::can_delete() ) {
				$this->render_confirm( $files, $key, $source->label() );
				continue;
			}
			$count = $files->quick_count( $key );
			if ( $count['count'] > 0 ) {
				$this->render_block( $files, $key, $source->label() );
			} elseif ( ! in_array( $key, $detected, true ) ) {
				printf(
					'<div class="notice notice-success inline" id="%s"><p>%s</p></div>',
					esc_attr( 'vakanssi-legacy-files-' . $key ),
					esc_html( self::clean_message( $source->label() ) )
				);
			}
		}
	}

	/**
	 * "Nothing left" wording, shared with the finish note.
	 *
	 * @param string $label Source plugin name.
	 * @return string
	 */
	public static function clean_message( $label ) {
		return sprintf(
			/* translators: %s: source plugin name. */
			__( 'No CV files from %s are left in its uploads folder. You can now deactivate it.', 'vakanssi' ),
			$label
		);
	}

	/**
	 * The result or error of the last batch, and the auto-continue.
	 *
	 * @param string $source_key Source key.
	 * @return void
	 */
	private function render_result( $source_key ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display state; the continue nonce is verified below before anything resubmits.
		$error    = self::view_arg( 'legacy_error' );
		$done     = self::view_arg( 'legacy_done' );
		$continue = self::view_arg( 'legacy_continue' );
		$nonce    = isset( $_GET['legacy_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['legacy_nonce'] ) ) : '';
		$deleted  = isset( $_GET['deleted'] ) ? absint( $_GET['deleted'] ) : 0;
		$kept     = isset( $_GET['kept'] ) ? absint( $_GET['kept'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '' !== $error ) {
			printf( '<div class="notice notice-error inline"><p>%s</p></div>', esc_html( self::error_message( $error ) ) );
			return;
		}

		if ( '' !== $done ) {
			$text = sprintf(
				/* translators: %s: number of files. */
				_n( '%s old CV file deleted.', '%s old CV files deleted.', $deleted, 'vakanssi' ),
				number_format_i18n( $deleted )
			);
			if ( $kept > 0 ) {
				$text .= ' ' . sprintf(
					/* translators: %s: number of files. */
					_n( '%s file was left in place because it changed or could not be deleted.', '%s files were left in place because they changed or could not be deleted.', $kept, 'vakanssi' ),
					number_format_i18n( $kept )
				);
			}
			printf( '<div class="notice notice-success inline"><p>%s</p></div>', esc_html( $text ) );
			return;
		}

		$group = in_array( $continue, array( LegacyFiles::GROUP_COPIED, LegacyFiles::GROUP_UNCOPIED ), true ) ? $continue : '';
		if ( '' === $group || ! is_array( get_option( self::RUN_PREFIX . $source_key ) ) ) {
			return;
		}
		$form_id = 'vakanssi-legacy-continue-' . $source_key;
		?>
		<div class="notice notice-info inline">
			<p><?php esc_html_e( 'Deleting old CV files in small batches. Keep this page open.', 'vakanssi' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="<?php echo esc_attr( $form_id ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<input type="hidden" name="group" value="<?php echo esc_attr( $group ); ?>" />
				<input type="hidden" name="source" value="<?php echo esc_attr( $source_key ); ?>" />
				<?php wp_nonce_field( self::nonce_action( $group, $source_key ) ); ?>
				<p><button type="submit" class="button"><?php esc_html_e( 'Continue deleting', 'vakanssi' ); ?></button></p>
			</form>
		</div>
		<?php
		// Only a redirect from a batch may resubmit by itself: a link someone
		// sent cannot make an admin's browser delete files.
		if ( wp_verify_nonce( $nonce, self::continue_action( $group, $source_key ) ) ) {
			ImportAssets::enqueue_auto_continue( $form_id );
		}
	}

	/**
	 * A display-only query argument of these screens (which source, which
	 * step, which tab), as a key. The one place they are read: it only picks
	 * what to show, and every action is a nonce-checked POST.
	 *
	 * @param string $name Argument name.
	 * @return string '' when absent.
	 */
	private static function view_arg( $name ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display state only; selects what is shown, writes nothing.
		return isset( $_GET[ $name ] ) ? sanitize_key( wp_unslash( $_GET[ $name ] ) ) : '';
	}

	/**
	 * Option holding a user's confirmation check of a source.
	 *
	 * @param string $source_key Source key.
	 * @param int    $user_id    User id (default: the current user).
	 * @return string
	 */
	public static function confirm_store( $source_key, $user_id = 0 ) {
		return LegacyFiles::CHECK_PREFIX . $source_key . '_user_' . ( $user_id ? (int) $user_id : get_current_user_id() );
	}

	/**
	 * Remove every user's confirmation check of these sources that is older
	 * than a check may resume ({@see LegacyFiles::check()}), so nobody is
	 * still using it. Found by option name, so a user who lost the role or
	 * is not a member of this site is swept too. A newer one is kept.
	 *
	 * @param array<int, string> $source_keys Source keys.
	 * @return void
	 */
	private static function drop_stale_checks( array $source_keys ) {
		global $wpdb;

		foreach ( $source_keys as $key ) {
			$names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- this plugin's own per-user options, found by name prefix; no WordPress API lists options by prefix, and the list must be fresh.
				$wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( LegacyFiles::CHECK_PREFIX . $key . '_user_' ) . '%' )
			);
			foreach ( (array) $names as $store ) {
				$state = get_option( $store );
				if ( false !== $state && ( ! is_array( $state ) || ! isset( $state['time'] ) || time() - (int) $state['time'] >= LegacyFiles::CACHE_TTL ) ) {
					delete_option( $store );
				}
			}
		}
	}

	/**
	 * Whether a saved run is one a visit may mark: left behind, with no batch
	 * for {@see ImportLock::STALE_AFTER} (a run saved before batches were
	 * timed counts as left behind), and its summary not dropped yet.
	 *
	 * @param mixed $run Saved run.
	 * @return bool
	 */
	private static function abandoned( $run ) {
		return is_array( $run ) && empty( $run['summary_dropped'] )
			&& time() - ( isset( $run['time'] ) ? (int) $run['time'] : 0 ) >= ImportLock::STALE_AFTER;
	}

	/**
	 * "Checking old CV files: X of Y" while a check is not finished, with a
	 * form the page submits again by itself to sort the next step.
	 *
	 * @param string               $source_key Source key.
	 * @param string               $label      Source plugin name.
	 * @param array<string, mixed> $state      Check result.
	 * @param bool                 $confirm    On the confirmation.
	 * @return void
	 */
	private function render_checking( $source_key, $label, array $state, $confirm ) {
		$form_id = 'vakanssi-legacy-check-' . $source_key;
		// A "continue checking" load that found no saved progress started over:
		// the site did not keep it. Reloading by itself would hash the same
		// files again and again, so it waits for a click instead.
		$stalled = '' !== self::view_arg( 'legacy_check' ) && empty( $state['resumed'] );
		?>
		<div class="notice notice-info inline vakanssi-legacy-files" id="<?php echo esc_attr( 'vakanssi-legacy-files-' . $source_key ); ?>">
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: source plugin name, 2: files checked so far, 3: files in all. */
						__( 'Checking old CV files from %1$s: %2$s of %3$s.', 'vakanssi' ),
						$label,
						number_format_i18n( (int) $state['checked'] ),
						number_format_i18n( (int) $state['total'] )
					)
				);
				?>
			</p>
			<?php if ( $stalled ) : ?>
				<p><?php esc_html_e( 'Progress was not saved, so checking started over and stopped here. Click Continue checking to go on.', 'vakanssi' ); ?></p>
			<?php endif; ?>
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" id="<?php echo esc_attr( $form_id ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( Admin::MENU_SLUG . '-tools' ); ?>" />
				<input type="hidden" name="tab" value="import" />
				<input type="hidden" name="legacy_check" value="1" />
				<?php if ( $confirm ) : ?>
					<input type="hidden" name="legacy_confirm" value="<?php echo esc_attr( $source_key ); ?>" />
				<?php endif; ?>
				<p><button type="submit" class="button"><?php esc_html_e( 'Continue checking', 'vakanssi' ); ?></button></p>
			</form>
		</div>
		<?php
		if ( ! $stalled ) {
			ImportAssets::enqueue_auto_continue( $form_id );
		}
	}

	/**
	 * Message for a refused batch.
	 *
	 * @param string $code Error code.
	 * @return string
	 */
	private static function error_message( $code ) {
		$messages = array(
			'import_not_done'     => __( 'The import from this plugin has not finished. Finish it, then delete the old files.', 'vakanssi' ),
			'new_applications'    => __( 'This plugin has new applications that are not imported yet. Run the import again, then delete the old files.', 'vakanssi' ),
			'locked'              => __( 'An import or a cleanup is running for this plugin. Try again in a minute.', 'vakanssi' ),
			'nothing_to_continue' => __( 'There is no cleanup to continue. Start it again below.', 'vakanssi' ),
			'unknown_source'      => __( 'That import source is no longer available.', 'vakanssi' ),
			'storage_invalid'     => __( 'Vakanssi cannot reach its own CV storage folder, so it cannot check which old files it has a copy of. Fix the storage location first.', 'vakanssi' ),
		);

		return isset( $messages[ $code ] ) ? $messages[ $code ] : __( 'The old files could not be deleted. Please try again.', 'vakanssi' );
	}

	/**
	 * The per-source block: what is left, and the two delete actions.
	 *
	 * @param LegacyFiles $files      Service.
	 * @param string      $source_key Source key.
	 * @param string      $label      Source plugin name.
	 * @return void
	 */
	private function render_block( LegacyFiles $files, $source_key, $label ) {
		$state = $files->check( $source_key, LegacyFiles::summary_store( $source_key ) );
		if ( ! $state['done'] ) {
			$this->render_checking( $source_key, $label, $state, false );
			return;
		}
		$summary = $files->view( $state );
		$blocker = LegacyFiles::blocker( $source_key );
		$can     = self::can_delete();
		?>
		<div class="notice notice-warning inline vakanssi-legacy-files" id="<?php echo esc_attr( 'vakanssi-legacy-files-' . $source_key ); ?>">
			<h3><?php echo esc_html( sprintf( /* translators: %s: source plugin name. */ __( 'Old CV files from %s', 'vakanssi' ), $label ) ); ?></h3>
			<p><?php echo esc_html( sprintf( /* translators: %s: source plugin name. */ __( '%s keeps the CV files applicants sent in its uploads folder, which your web server may serve to anyone with the link. Back up your site, check the imported applications, then delete the old files.', 'vakanssi' ), $label ) ); ?></p>
			<?php if ( '' !== $blocker ) : ?>
				<p><strong><?php echo esc_html( self::error_message( $blocker ) ); ?></strong></p>
			<?php elseif ( ! $can ) : ?>
				<p><?php esc_html_e( 'Ask a site administrator to delete them.', 'vakanssi' ); ?></p>
			<?php endif; ?>

			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: number of files. */
						_n( '%s file has a checked copy in Vakanssi.', '%s files have a checked copy in Vakanssi.', $summary['copied'], 'vakanssi' ),
						number_format_i18n( $summary['copied'] )
					)
				);
				?>
			</p>
			<?php if ( $summary['copied'] > 0 && '' === $blocker && $can ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
					<input type="hidden" name="group" value="<?php echo esc_attr( LegacyFiles::GROUP_COPIED ); ?>" />
					<input type="hidden" name="source" value="<?php echo esc_attr( $source_key ); ?>" />
					<input type="hidden" name="start" value="1" />
					<?php wp_nonce_field( self::nonce_action( LegacyFiles::GROUP_COPIED, $source_key ) ); ?>
					<p><button type="submit" class="button button-primary">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: number of files. */
								_n( 'Delete %s copied CV file', 'Delete %s copied CV files', $summary['copied'], 'vakanssi' ),
								number_format_i18n( $summary['copied'] )
							)
						);
						?>
					</button></p>
				</form>
			<?php endif; ?>

			<?php if ( $summary['uncopied'] > 0 ) : ?>
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: number of files. */
							_n( '%s file has no copy in Vakanssi. It may be a file the import refused, a CV from an application that was not imported, or a CV your retention settings already removed from Vakanssi. Deleting it removes the only copy.', '%s files have no copy in Vakanssi. They may be files the import refused, CVs from applications that were not imported, or CVs your retention settings already removed from Vakanssi. Deleting them removes the only copy.', $summary['uncopied'], 'vakanssi' ),
							number_format_i18n( $summary['uncopied'] )
						)
					);
					?>
				</p>
				<?php $this->render_paths( $summary ); ?>
				<?php if ( '' === $blocker && $can ) : ?>
					<?php
					$confirm_url = add_query_arg(
						array(
							'page'           => Admin::MENU_SLUG . '-tools',
							'tab'            => 'import',
							'legacy_confirm' => $source_key,
						),
						admin_url( 'admin.php' )
					) . '#vakanssi-legacy-files-' . $source_key;
					?>
					<p><a class="button" href="<?php echo esc_url( $confirm_url ); ?>">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: number of files. */
								_n( 'Delete %s file Vakanssi has no copy of', 'Delete %s files Vakanssi has no copy of', $summary['uncopied'], 'vakanssi' ),
								number_format_i18n( $summary['uncopied'] )
							)
						);
						?>
					</a></p>
				<?php endif; ?>
			<?php endif; ?>

			<?php if ( $summary['elsewhere'] > 0 ) : ?>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: number of files, 2: source plugin name. */
							_n( '%1$s more CV file from %2$s is in your Media Library. Vakanssi does not delete it; remove it in Media if you no longer need it.', '%1$s more CV files from %2$s are in your Media Library. Vakanssi does not delete them; remove them in Media if you no longer need them.', $summary['elsewhere'], 'vakanssi' ),
							number_format_i18n( $summary['elsewhere'] ),
							$label
						)
					);
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The uncopied paths, capped with a "+N more" line.
	 *
	 * @param array<string, mixed> $summary Summary.
	 * @return void
	 */
	private function render_paths( array $summary ) {
		echo '<ul class="ul-disc">';
		foreach ( $summary['uncopied_paths'] as $path ) {
			echo '<li><code>' . esc_html( (string) $path ) . '</code></li>';
		}
		$rest = (int) $summary['uncopied'] - count( $summary['uncopied_paths'] );
		if ( $rest > 0 ) {
			/* translators: %s: number of files not listed. */
			echo '<li>' . esc_html( sprintf( _n( '+%s more', '+%s more', $rest, 'vakanssi' ), number_format_i18n( $rest ) ) ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Second step before deleting files with no copy, counted again now.
	 *
	 * @param LegacyFiles $files      Service.
	 * @param string      $source_key Source key.
	 * @param string      $label      Source plugin name.
	 * @return void
	 */
	private function render_confirm( LegacyFiles $files, $source_key, $label ) {
		// Counted again from the first file whenever the confirmation is
		// opened, in bounded steps; never from the block's summary.
		$state = $files->check( $source_key, self::confirm_store( $source_key ), '' === self::view_arg( 'legacy_check' ) );
		if ( ! $state['done'] ) {
			$this->render_checking( $source_key, $label, $state, true );
			return;
		}
		$summary = $files->view( $state );
		$blocker = LegacyFiles::blocker( $source_key );
		$back    = add_query_arg(
			array(
				'page' => Admin::MENU_SLUG . '-tools',
				'tab'  => 'import',
			),
			admin_url( 'admin.php' )
		);
		?>
		<div class="notice notice-error inline vakanssi-legacy-files" id="<?php echo esc_attr( 'vakanssi-legacy-files-' . $source_key ); ?>">
			<h3><?php echo esc_html( sprintf( /* translators: %s: source plugin name. */ __( 'Delete files Vakanssi has no copy of (%s)', 'vakanssi' ), $label ) ); ?></h3>
			<?php if ( '' !== $blocker ) : ?>
				<p><?php echo esc_html( self::error_message( $blocker ) ); ?></p>
			<?php elseif ( 0 === $summary['uncopied'] ) : ?>
				<p><?php esc_html_e( 'There are no files without a copy left.', 'vakanssi' ); ?></p>
			<?php else : ?>
				<p><strong>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: number of files. */
							_n( 'This permanently deletes %s file. Vakanssi has no copy of it, so it cannot be restored except from a backup.', 'This permanently deletes %s files. Vakanssi has no copy of them, so they cannot be restored except from a backup.', $summary['uncopied'], 'vakanssi' ),
							number_format_i18n( $summary['uncopied'] )
						)
					);
					?>
				</strong></p>
				<?php $this->render_paths( $summary ); ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
					<input type="hidden" name="group" value="<?php echo esc_attr( LegacyFiles::GROUP_UNCOPIED ); ?>" />
					<input type="hidden" name="source" value="<?php echo esc_attr( $source_key ); ?>" />
					<input type="hidden" name="start" value="1" />
					<input type="hidden" name="confirm" value="delete" />
					<input type="hidden" name="fp" value="<?php echo esc_attr( LegacyFiles::set_fingerprint( $state['uncopied'] ) ); ?>" />
					<?php wp_nonce_field( self::nonce_action( LegacyFiles::GROUP_UNCOPIED, $source_key ) ); ?>
					<p style="display:flex;flex-wrap:wrap;align-items:center;gap:12px;">
						<button type="submit" class="button button-primary"><?php echo esc_html( _n( 'Delete it permanently', 'Delete them permanently', $summary['uncopied'], 'vakanssi' ) ); ?></button>
						<a class="button-link" href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Cancel', 'vakanssi' ); ?></a>
					</p>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The reminder on Vakanssi screens, until the folders are clean.
	 *
	 * @return void
	 */
	public function maybe_notice() {
		// Only someone who can delete the files is told to: the HR role
		// manages Vakanssi but not the site.
		if ( ! self::can_delete() || self::is_snoozed( get_current_user_id() ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof \WP_Screen || false === strpos( (string) $screen->id, Admin::MENU_SLUG ) ) {
			return;
		}
		// Not where the block itself is showing.
		if ( false !== strpos( (string) $screen->id, Admin::MENU_SLUG . '-tools' ) && 'import' === self::view_arg( 'tab' ) ) {
			return;
		}

		$pending = ( new LegacyFiles() )->pending();
		if ( array() === $pending ) {
			return;
		}

		$url = add_query_arg(
			array(
				'page' => Admin::MENU_SLUG . '-tools',
				'tab'  => 'import',
			),
			admin_url( 'admin.php' )
		);
		?>
		<div class="notice notice-warning" id="vakanssi-legacy-files-notice">
			<?php foreach ( $pending as $row ) : ?>
				<p><?php echo esc_html( LegacyFiles::pending_message( $row ) ); ?></p>
			<?php endforeach; ?>
			<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:8px 0;">
				<a class="button button-primary" href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Review old CV files', 'vakanssi' ); ?></a>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0;">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::SNOOZE_ACTION ); ?>" />
					<?php wp_nonce_field( self::SNOOZE_ACTION ); ?>
					<button type="submit" class="button-link"><?php esc_html_e( 'Remind me in 7 days', 'vakanssi' ); ?></button>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Whether the user put the reminder off on this site.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	public static function is_snoozed( $user_id ) {
		$until = get_user_meta( (int) $user_id, self::SNOOZE_META, true );

		return is_array( $until ) && isset( $until[ get_current_blog_id() ] ) && (int) $until[ get_current_blog_id() ] > time();
	}

	/**
	 * "Remind me in 7 days".
	 *
	 * @return void
	 */
	public function handle_snooze() {
		check_admin_referer( self::SNOOZE_ACTION );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to change this notice.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		$until = get_user_meta( get_current_user_id(), self::SNOOZE_META, true );
		$until = is_array( $until ) ? $until : array();

		$until[ get_current_blog_id() ] = time() + self::SNOOZE_SECONDS;
		update_user_meta( get_current_user_id(), self::SNOOZE_META, $until );

		$referer = wp_get_referer();
		wp_safe_redirect( $referer ? $referer : admin_url( 'admin.php?page=' . Admin::MENU_SLUG ) );
		exit;
	}

	/**
	 * Add the Site Health test while a finished import's folder exists.
	 *
	 * @param array<string, mixed> $tests Site Health tests.
	 * @return array<string, mixed>
	 */
	public function add_test( $tests ) {
		if ( ! is_array( $tests ) || array() === ( new LegacyFiles() )->review_sources() ) {
			return $tests;
		}

		$tests['direct']['vakanssi_legacy_files'] = array(
			'label' => esc_html__( 'No old CV files are left in another plugin\'s uploads folder', 'vakanssi' ),
			'test'  => array( $this, 'site_health_test' ),
		);

		return $tests;
	}

	/**
	 * Site Health result: recommended while old CV files remain.
	 *
	 * @return array<string, mixed>
	 */
	public function site_health_test() {
		$pending = ( new LegacyFiles() )->pending();
		$lines   = array();
		foreach ( $pending as $row ) {
			$lines[] = esc_html( LegacyFiles::pending_message( $row ) );
		}

		return array(
			'label'       => array() === $pending
				? esc_html__( 'No old CV files are left in another plugin\'s uploads folder', 'vakanssi' )
				: esc_html__( 'Old CV files are still in another plugin\'s uploads folder', 'vakanssi' ),
			'status'      => array() === $pending ? 'good' : 'recommended',
			'badge'       => array(
				'label' => esc_html__( 'Vakanssi', 'vakanssi' ),
				'color' => 'blue',
			),
			'description' => '<p>' . ( array() === $pending
				? esc_html__( 'The plugins you imported from no longer keep CV files in their uploads folders.', 'vakanssi' )
				: implode( '</p><p>', $lines ) ) . '</p>',
			'actions'     => array() === $pending ? '' : '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . Admin::MENU_SLUG . '-tools&tab=import' ) ) . '">' . esc_html__( 'Review old CV files', 'vakanssi' ) . '</a></p>',
			'test'        => 'vakanssi_legacy_files',
		);
	}
}
