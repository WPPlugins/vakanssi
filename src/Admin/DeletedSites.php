<?php
/**
 * Leftovers of deleted sites: the screens and the actions.
 *
 * @package Vakanssi\Admin
 */

namespace Vakanssi\Admin;

use Vakanssi\Audit\AuditLogger;
use Vakanssi\Core\Multisite;
use Vakanssi\Security\ProtectedStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists the data that sites deleted while Vakanssi was not loaded left behind
 * ({@see Multisite::orphaned_sites()}) and removes it on a super admin's
 * confirmed click.
 *
 * Tools > Data shows one row per deleted site, every row ticked. "Remove
 * selected" posts the ticked ids and leads to a confirm screen built on the
 * server that lists exactly those ids with their counts; "Remove permanently"
 * posts them again under a second nonce, and only ids a fresh detection still
 * lists are touched ({@see Multisite::purge_orphaned_sites()}). "Stop
 * tracking these files" (only on a row whose files table was kept) follows
 * the same two steps. The result is kept for 60 seconds per user and shown
 * once; nothing about it goes in the URL beyond `vakanssi_orphans=done`.
 *
 * Every screen, action, the network notice, the Tools > Status row and the
 * Site Health test use one check, {@see Multisite::can_manage_orphans()}.
 */
final class DeletedSites {

	/**
	 * "Remove selected": the ticked ids go to the confirm screen.
	 */
	const ACTION_SELECT = 'vakanssi_orphans_purge';

	/**
	 * "Remove permanently" on the confirm screen.
	 */
	const ACTION_REMOVE = 'vakanssi_orphans_remove';

	/**
	 * "Stop tracking these files" on a row: goes to its confirm screen.
	 */
	const ACTION_FORGET_SELECT = 'vakanssi_orphans_forget';

	/**
	 * "Stop tracking" on the confirm screen.
	 */
	const ACTION_FORGET = 'vakanssi_orphans_forget_confirm';

	/**
	 * The field every form here carries its nonce in. Not `_wpnonce`: the
	 * Data tab already has a form with that field, and several of these
	 * forms share one page, so each nonce input is printed without an id.
	 */
	const NONCE_FIELD = 'vakanssi_orphans_nonce';

	/**
	 * Per-user transient holding what the confirm screen shows (key + user id).
	 */
	const CONFIRM_TRANSIENT = 'vakanssi_orphans_confirm_';

	/**
	 * Per-user transient holding the last result (key + user id).
	 */
	const RESULT_TRANSIENT = 'vakanssi_orphans_result_';

	/**
	 * Seconds the result waits to be shown.
	 */
	const RESULT_TTL = 60;

	/**
	 * Seconds the confirm screen's list waits to be shown. It is consumed when
	 * the Data tab renders it, so this only bounds a redirect that was never
	 * followed: such a list must not replace the Data tab minutes later.
	 */
	const CONFIRM_TTL = 60;

	/**
	 * Per-user transient holding the ids a confirm screen showed, and for
	 * which action (key + user id). Written when the confirm screen is
	 * rendered and consumed by the next Remove permanently or Stop tracking
	 * post, which acts only on posted ids that are also in it.
	 */
	const CONFIRMED_TRANSIENT = 'vakanssi_orphans_confirmed_';

	/**
	 * Seconds a shown confirm screen stays usable.
	 */
	const CONFIRMED_TTL = 900;

	/**
	 * Detection and removal.
	 *
	 * @var Multisite
	 */
	private $multisite;

	/**
	 * @param Multisite|null $multisite Detection and removal; null makes a plain one.
	 */
	public function __construct( ?Multisite $multisite = null ) {
		$this->multisite = $multisite ? $multisite : new Multisite();
	}

	/**
	 * Hook registration. Multisite only: there are no deleted sites elsewhere.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! is_multisite() ) {
			return;
		}

		add_action( 'admin_post_vakanssi_orphans_purge', array( $this, 'handle_select' ) );
		add_action( 'admin_post_vakanssi_orphans_remove', array( $this, 'handle_remove' ) );
		add_action( 'admin_post_vakanssi_orphans_forget', array( $this, 'handle_forget_select' ) );
		add_action( 'admin_post_vakanssi_orphans_forget_confirm', array( $this, 'handle_forget' ) );
		add_action( 'network_admin_notices', array( $this, 'network_notice' ) );
	}

	/**
	 * The Tools > Data screen URL.
	 *
	 * @param bool $done Add `vakanssi_orphans=done` (a result is waiting).
	 * @return string
	 */
	public static function data_url( $done = false ) {
		$url = add_query_arg(
			array(
				'page' => Admin::MENU_SLUG . '-tools',
				'tab'  => 'data',
			),
			admin_url( 'admin.php' )
		);

		return $done ? add_query_arg( 'vakanssi_orphans', 'done', $url ) : $url;
	}

	// Actions.

	/**
	 * "Remove selected": keep the ticked ids a fresh detection lists, for the
	 * confirm screen. Deletes nothing.
	 *
	 * @return void
	 */
	public function handle_select() {
		$this->refuse_unless_allowed();
		$this->go_to_confirm( 'remove', $this->verified_ids( self::ACTION_SELECT ) );
	}

	/**
	 * "Stop tracking these files" on a row: keep that id, when a fresh
	 * detection lists it with only its files table left, for the confirm
	 * screen. Deletes nothing.
	 *
	 * @return void
	 */
	public function handle_forget_select() {
		$this->refuse_unless_allowed();
		$this->go_to_confirm( 'forget', $this->verified_ids( self::ACTION_FORGET_SELECT ) );
	}

	/**
	 * "Remove permanently": remove what the confirmed deleted sites left
	 * behind, for the ids that a fresh detection still lists.
	 *
	 * @return void
	 */
	public function handle_remove() {
		$this->refuse_unless_allowed();
		$ids = $this->confirmed( 'remove', $this->verified_ids( self::ACTION_REMOVE ) );
		if ( null === $ids ) {
			$this->finish(
				array(
					'mode'    => 'remove',
					'expired' => true,
				)
			);
			return;
		}
		// The lock is released inside, in a finally, before this returns, so
		// the redirect below never leaves it held.
		$result = $this->multisite->purge_orphaned_sites( $ids );
		if ( empty( $result['busy'] ) && empty( $result['error'] ) ) {
			$this->audit(
				'deleted_sites_removed',
				array(
					'requested' => count( $ids ),
					'removed'   => count( $result['removed'] ),
					'kept'      => count( $result['kept'] ),
					'skipped'   => count( $result['live'] ) + count( $result['failed'] ),
					'remaining' => (int) $result['remaining'],
				)
			);
		}

		$this->finish( $result + array( 'mode' => 'remove' ) );
	}

	/**
	 * "Stop tracking": drop the confirmed deleted sites' kept files tables
	 * and nothing else. No file is deleted.
	 *
	 * @return void
	 */
	public function handle_forget() {
		$this->refuse_unless_allowed();
		$ids = $this->confirmed( 'forget', $this->verified_ids( self::ACTION_FORGET ) );
		if ( null === $ids ) {
			$this->finish(
				array(
					'mode'    => 'forget',
					'expired' => true,
				)
			);
			return;
		}
		$result = $this->multisite->forget_orphaned_sites( $ids );
		if ( empty( $result['busy'] ) && empty( $result['error'] ) ) {
			$this->audit(
				'deleted_sites_forgotten',
				array(
					'requested' => count( $ids ),
					'forgotten' => count( $result['forgotten'] ),
					'skipped'   => count( $result['skipped'] ),
				)
			);
		}

		$this->finish( $result + array( 'mode' => 'forget' ) );
	}

	/**
	 * 403 for anyone but a super admin who can delete sites.
	 *
	 * @return void
	 */
	private function refuse_unless_allowed() {
		if ( ! Multisite::can_manage_orphans() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Check the request's nonce for $action (WordPress refuses the request
	 * with a 403 when it fails), then read the posted site ids.
	 *
	 * @param string $action Nonce action of the form that was posted.
	 * @return array<int, int>
	 */
	private function verified_ids( $action ) {
		check_admin_referer( $action, self::NONCE_FIELD );
		$raw = isset( $_POST['site_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['site_ids'] ) ) : array();

		return array_values( array_unique( array_filter( $raw ) ) );
	}

	/**
	 * The posted ids that the last confirm screen this user saw also showed,
	 * for $mode. Consumes that record.
	 *
	 * @param string          $mode   `remove` or `forget`.
	 * @param array<int, int> $posted Posted ids.
	 * @return array<int, int>|null Null when no confirm screen for $mode is on
	 *                              record, or none of the posted ids was on it
	 *                              (a form from another tab, or one already used).
	 */
	private function confirmed( $mode, array $posted ) {
		$key   = self::CONFIRMED_TRANSIENT . get_current_user_id();
		$state = get_transient( $key );
		delete_transient( $key );
		if ( ! is_array( $state ) || ! isset( $state['mode'], $state['ids'] ) || $mode !== $state['mode'] ) {
			return null;
		}

		$ids = array_values( array_intersect( $posted, array_map( 'intval', (array) $state['ids'] ) ) );

		return array() === $ids ? null : $ids;
	}

	/**
	 * Store what the confirm screen lists (the posted ids a fresh detection
	 * lists, and for Stop tracking only those with nothing but the files
	 * table left) and go there.
	 *
	 * @param string          $mode `remove` or `forget`.
	 * @param array<int, int> $ids  Posted ids.
	 * @return void
	 */
	private function go_to_confirm( $mode, array $ids ) {
		if ( array() === $ids ) {
			$this->finish( array( 'mode' => 'none' ) );
			return;
		}

		$found = $this->multisite->orphaned_sites( false );
		if ( $found['error'] ) {
			$this->finish(
				array(
					'mode'  => $mode,
					'error' => true,
				)
			);
			return;
		}

		$listed = array();
		foreach ( $ids as $id ) {
			if ( isset( $found['sites'][ $id ] ) && ( 'remove' === $mode || $found['sites'][ $id ]['retry'] ) ) {
				$listed[] = $id;
			}
		}

		set_transient(
			self::CONFIRM_TRANSIENT . get_current_user_id(),
			array(
				'mode'    => $mode,
				'ids'     => $listed,
				'dropped' => count( $ids ) - count( $listed ),
			),
			self::CONFIRM_TTL
		);

		wp_safe_redirect( add_query_arg( 'vakanssi_orphans', 'confirm', self::data_url() ) );
		exit;
	}

	/**
	 * Keep the result for the Data tab and go there.
	 *
	 * @param array<string, mixed> $result Result.
	 * @return void
	 */
	private function finish( array $result ) {
		$user = get_current_user_id();
		delete_transient( self::CONFIRM_TRANSIENT . $user );
		set_transient( self::RESULT_TRANSIENT . $user, $result, self::RESULT_TTL );

		wp_safe_redirect( self::data_url( true ) . '#vakanssi-orphans-result' );
		exit;
	}

	/**
	 * An audit row on the current site: counts only, no names or paths.
	 *
	 * @param string            $action Action key.
	 * @param array<string,int> $counts Counts.
	 * @return void
	 */
	private function audit( $action, array $counts ) {
		try {
			( new AuditLogger() )->log( 'system', 0, $action, $counts );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	// Screens.

	/**
	 * The confirm screen, when one is waiting for this user. Shown once: a
	 * reload goes back to the list. Returns whether it rendered, so the
	 * caller shows nothing else on the tab.
	 *
	 * @return bool
	 */
	public function render_confirm() {
		if ( ! Multisite::can_manage_orphans() ) {
			return false;
		}

		$key   = self::CONFIRM_TRANSIENT . get_current_user_id();
		$state = get_transient( $key );
		if ( ! is_array( $state ) ) {
			return false;
		}
		delete_transient( $key );

		$mode  = isset( $state['mode'] ) && 'forget' === $state['mode'] ? 'forget' : 'remove';
		$found = $this->multisite->orphaned_sites();
		$rows  = array();
		foreach ( isset( $state['ids'] ) ? (array) $state['ids'] : array() as $id ) {
			$id = (int) $id;
			if ( ! $found['error'] && isset( $found['sites'][ $id ] ) && ( 'remove' === $mode || $found['sites'][ $id ]['retry'] ) ) {
				$rows[ $id ] = $found['sites'][ $id ];
			}
		}
		$dropped = ( isset( $state['dropped'] ) ? (int) $state['dropped'] : 0 ) + count( (array) ( isset( $state['ids'] ) ? $state['ids'] : array() ) ) - count( $rows );

		if ( $found['error'] ) {
			self::notice( 'error', array( __( 'Vakanssi could not read the list of deleted sites from the database, so there is nothing to confirm. Try again.', 'vakanssi' ) ) );
			return false;
		}
		if ( array() === $rows ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'None of the selected sites is listed any more, so there is nothing to confirm.', 'vakanssi' ) . '</p></div>';
			return false;
		}

		$forget = 'forget' === $mode;
		set_transient(
			self::CONFIRMED_TRANSIENT . get_current_user_id(),
			array(
				'mode' => $mode,
				'ids'  => array_keys( $rows ),
			),
			self::CONFIRMED_TTL
		);
		SettingsUi::grid_open();
		SettingsUi::card_open(
			'shield',
			$forget ? __( 'Stop tracking these files', 'vakanssi' ) : __( 'Remove data from deleted sites', 'vakanssi' ),
			__( 'Check the list, then confirm.', 'vakanssi' ),
			'is-wide is-danger',
			'',
			'deleted-sites-confirm'
		);

		echo '<p>' . esc_html(
			$forget
				? __( 'The CV files listed here stay on the server and Vakanssi will no longer show or remove them.', 'vakanssi' )
				: __( 'This permanently deletes the candidate records and CV files these deleted sites left behind. It cannot be undone.', 'vakanssi' )
		) . '</p>';

		$this->render_table( $rows, false );

		if ( $dropped > 0 ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %d: number of selected sites no longer listed. */
					_n( '%d selected site is no longer listed and was left out.', '%d selected sites are no longer listed and were left out.', $dropped, 'vakanssi' ),
					$dropped
				)
			) . '</p>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $forget ? self::ACTION_FORGET : self::ACTION_REMOVE ) . '" />';
		self::nonce_input( $forget ? self::ACTION_FORGET : self::ACTION_REMOVE );
		foreach ( array_keys( $rows ) as $id ) {
			echo '<input type="hidden" name="site_ids[]" value="' . esc_attr( (string) $id ) . '" />';
		}
		echo '<p>';
		submit_button( $forget ? __( 'Stop tracking', 'vakanssi' ) : __( 'Remove permanently', 'vakanssi' ), 'delete', 'vakanssi_orphans_confirm', false );
		echo ' <a class="button" href="' . esc_url( self::data_url() ) . '">' . esc_html__( 'Cancel', 'vakanssi' ) . '</a>';
		echo '</p>';
		echo '</form>';

		SettingsUi::card_close();
		SettingsUi::grid_close();

		return true;
	}

	/**
	 * The last result for this user, shown once.
	 *
	 * @return void
	 */
	public function render_result() {
		if ( ! Multisite::can_manage_orphans() ) {
			return;
		}

		$key    = self::RESULT_TRANSIENT . get_current_user_id();
		$result = get_transient( $key );
		if ( ! is_array( $result ) ) {
			return;
		}
		delete_transient( $key );

		if ( ! empty( $result['busy'] ) ) {
			self::notice( 'error', array( __( 'A cleanup is already running.', 'vakanssi' ) ) );
			return;
		}
		if ( ! empty( $result['error'] ) ) {
			self::notice( 'error', array( __( 'Vakanssi could not read the list of deleted sites from the database, so nothing was changed. Try again.', 'vakanssi' ) ) );
			return;
		}

		$mode = isset( $result['mode'] ) ? (string) $result['mode'] : '';
		if ( 'none' === $mode ) {
			self::notice( 'warning', array( __( 'No site was selected, so nothing was changed.', 'vakanssi' ) ) );
			return;
		}
		if ( ! empty( $result['expired'] ) ) {
			self::notice( 'warning', array( __( 'Nothing was changed: that confirmation expired, was already used or was replaced by a newer one. Select the sites again.', 'vakanssi' ) ) );
			return;
		}

		if ( 'forget' === $mode ) {
			$forgotten = count( isset( $result['forgotten'] ) ? (array) $result['forgotten'] : array() );
			$skipped   = count( isset( $result['skipped'] ) ? (array) $result['skipped'] : array() );
			$failed    = count( isset( $result['failed'] ) ? (array) $result['failed'] : array() );
			$lines     = array();
			if ( $forgotten > 0 ) {
				$lines[] = sprintf(
					/* translators: %d: number of deleted sites. */
					_n( 'Vakanssi stopped tracking the files of %d deleted site. The files stay on the server.', 'Vakanssi stopped tracking the files of %d deleted sites. The files stay on the server.', $forgotten, 'vakanssi' ),
					$forgotten
				);
			} elseif ( 0 === $skipped && 0 === $failed ) {
				$lines[] = __( 'Nothing was changed: none of the confirmed sites is listed any more.', 'vakanssi' );
			}
			if ( $skipped > 0 ) {
				$lines[] = sprintf(
					/* translators: %d: number of deleted sites. */
					_n( '%d site was left alone because it changed since the list was shown.', '%d sites were left alone because they changed since the list was shown.', $skipped, 'vakanssi' ),
					$skipped
				);
			}
			if ( $failed > 0 ) {
				$lines[] = sprintf(
					/* translators: %d: number of deleted sites. */
					_n( '%d site was left alone because of a database error. Its list of CV files was kept. Try again.', '%d sites were left alone because of a database error. Their lists of CV files were kept. Try again.', $failed, 'vakanssi' ),
					$failed
				);
			}
			self::notice( $skipped > 0 || $failed > 0 || 0 === $forgotten ? 'warning' : 'success', $lines );
			return;
		}

		$removed   = count( isset( $result['removed'] ) ? (array) $result['removed'] : array() );
		$kept      = isset( $result['kept'] ) ? (array) $result['kept'] : array();
		$live      = isset( $result['live'] ) ? (array) $result['live'] : array();
		$failed    = isset( $result['failed'] ) ? (array) $result['failed'] : array();
		$remaining = isset( $result['remaining'] ) ? (int) $result['remaining'] : 0;

		if ( empty( $result['handled'] ) && 0 === $remaining ) {
			self::notice( 'warning', array( __( 'Nothing was removed: none of the confirmed sites is listed any more.', 'vakanssi' ) ) );
			return;
		}

		$lines = array();
		if ( $removed > 0 ) {
			$lines[] = sprintf(
				/* translators: %d: number of deleted sites. */
				_n( 'Removed the data of %d deleted site.', 'Removed the data of %d deleted sites.', $removed, 'vakanssi' ),
				$removed
			);
		}
		foreach ( $kept as $site ) {
			$lines[] = sprintf(
				/* translators: 1: site ID, 2: why it could not be fully removed. */
				__( 'Site %1$d could not be fully removed: %2$s', 'vakanssi' ),
				(int) $site['id'],
				self::reason_text( (string) $site['reason'], (string) $site['path'], (int) $site['missing'] )
			);
		}
		foreach ( $live as $id ) {
			$lines[] = sprintf(
				/* translators: %d: site ID. */
				__( 'Site %d: a site with this ID exists now, so its database tables were kept. Any CV files Vakanssi could delete from the old site\'s folders were already deleted.', 'vakanssi' ),
				(int) $id
			);
		}
		foreach ( $failed as $failure ) {
			$lines[] = self::failure_text( (array) $failure );
		}
		if ( $remaining > 0 ) {
			$lines[] = sprintf(
				/* translators: %d: number of selected sites not handled yet. */
				_n( '%d selected site remains. Remove it again from the list below.', '%d selected sites remain. Remove them again from the list below.', $remaining, 'vakanssi' ),
				$remaining
			);
		}

		self::notice( array() === $kept && array() === $live && array() === $failed && 0 === $remaining ? 'success' : 'warning', $lines );
	}

	/**
	 * Plain words for one `failed` entry of a removal.
	 *
	 * @param array<string, mixed> $failure `{id, stage, dropped}`.
	 * @return string
	 */
	private static function failure_text( array $failure ) {
		$id    = isset( $failure['id'] ) ? (int) $failure['id'] : 0;
		$stage = isset( $failure['stage'] ) ? (string) $failure['stage'] : '';

		if ( 'names' === $stage ) {
			return sprintf(
				/* translators: %d: site ID. */
				__( 'Site %d was not removed: Vakanssi could not read its list of CV files from the database, so nothing was deleted. Try again.', 'vakanssi' ),
				$id
			);
		}
		if ( 'drop' === $stage && ! empty( $failure['dropped'] ) ) {
			return sprintf(
				/* translators: %d: site ID. */
				__( 'Site %d: a database error stopped the removal part-way. Some of its database tables were removed; its list of CV files was kept. Any CV files Vakanssi could delete from its folders were already deleted. Try again.', 'vakanssi' ),
				$id
			);
		}

		return sprintf(
			/* translators: %d: site ID. */
			__( 'Site %d: a database error stopped the removal before any of its database tables were removed, so they were kept. Any CV files Vakanssi could delete from its folders were already deleted. Try again.', 'vakanssi' ),
			$id
		);
	}

	/**
	 * The Data tab card: one row per deleted site, every row ticked. Nothing
	 * when there is nothing to list.
	 *
	 * @return void
	 */
	public function render_card() {
		if ( ! Multisite::can_manage_orphans() ) {
			return;
		}

		$found = $this->multisite->orphaned_sites();
		if ( ! $found['error'] && array() === $found['sites'] ) {
			return;
		}

		SettingsUi::card_open(
			'shield',
			__( 'Data from deleted sites', 'vakanssi' ),
			__( 'Candidate data and CV files left by sites deleted while Vakanssi could not clean up.', 'vakanssi' ),
			'is-wide is-danger',
			'',
			'deleted-sites'
		);

		if ( $found['error'] ) {
			echo '<p>' . esc_html__( 'Vakanssi could not read the list of deleted sites from the database. Reload the page to try again.', 'vakanssi' ) . '</p>';
			SettingsUi::card_close();
			return;
		}

		echo '<p>' . esc_html__( 'Removing deletes these records and files for good. Sites you untick are left as they are.', 'vakanssi' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_SELECT ) . '" />';
		self::nonce_input( self::ACTION_SELECT );
		$this->render_table( $found['sites'], true );
		echo '<p>';
		submit_button( __( 'Remove selected', 'vakanssi' ), 'delete', 'vakanssi_orphans_select', false );
		echo '</p>';
		echo '</form>';

		// One form per Stop tracking button, outside the list's form (forms
		// cannot nest); each button names its form.
		foreach ( $found['sites'] as $id => $site ) {
			if ( ! $site['retry'] ) {
				continue;
			}
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="vakanssi-forget-' . esc_attr( (string) $id ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_FORGET_SELECT ) . '" />';
			echo '<input type="hidden" name="site_ids[]" value="' . esc_attr( (string) $id ) . '" />';
			self::nonce_input( self::ACTION_FORGET_SELECT );
			echo '</form>';
		}

		SettingsUi::card_close();
	}

	/**
	 * The table of deleted sites.
	 *
	 * @param array<int, array<string, mixed>> $sites      Rows from orphaned_sites().
	 * @param bool                             $selectable Checkboxes and Stop tracking buttons.
	 * @return void
	 */
	private function render_table( array $sites, $selectable ) {
		echo '<table class="widefat striped vakanssi-deleted-sites"><thead><tr>';
		if ( $selectable ) {
			// Core's admin script ticks or unticks every row from this box;
			// without it every row stays ticked, as rendered.
			printf(
				'<td class="manage-column check-column"><input type="checkbox" id="vakanssi-deleted-sites-all" checked="checked" /><label for="vakanssi-deleted-sites-all" class="screen-reader-text">%s</label></td>',
				esc_html__( 'Select all deleted sites', 'vakanssi' )
			);
		}
		echo '<th scope="col">' . esc_html__( 'Site ID', 'vakanssi' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Candidates', 'vakanssi' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'CV files', 'vakanssi' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Status', 'vakanssi' ) . '</th>';
		if ( $selectable ) {
			echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'vakanssi' ) . '</span></th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $sites as $id => $site ) {
			$id = (int) $id;
			echo '<tr>';
			if ( $selectable ) {
				printf(
					'<th scope="row" class="check-column"><input type="checkbox" name="site_ids[]" value="%1$s" id="vakanssi-deleted-site-%1$s" checked="checked" /><label for="vakanssi-deleted-site-%1$s" class="screen-reader-text">%2$s</label></th>',
					esc_attr( (string) $id ),
					/* translators: %d: site ID. */
					esc_html( sprintf( __( 'Select site %d', 'vakanssi' ), $id ) )
				);
			}
			echo '<td>' . esc_html( (string) $id ) . '</td>';
			echo '<td>' . esc_html( (string) (int) $site['candidates'] ) . '</td>';
			echo '<td>' . esc_html( (string) (int) $site['files'] ) . '</td>';
			echo '<td>' . wp_kses( self::html( $this->status_text( $id, ! empty( $site['retry'] ) ) ), array( 'bdi' => array() ) ) . '</td>';
			if ( $selectable ) {
				echo '<td>';
				if ( ! empty( $site['retry'] ) ) {
					printf(
						'<button type="submit" class="button-link" form="vakanssi-forget-%1$s">%2$s<span class="screen-reader-text"> %3$s</span></button>',
						esc_attr( (string) $id ),
						esc_html__( 'Stop tracking these files', 'vakanssi' ),
						/* translators: %d: site ID. */
						esc_html( sprintf( __( 'of site %d', 'vakanssi' ), $id ) )
					);
				}
				echo '</td>';
			}
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * A row's status: new, or why an earlier removal kept its files table.
	 *
	 * @param int  $id    Site id.
	 * @param bool $retry Only the files table is left.
	 * @return string
	 */
	private function status_text( $id, $retry ) {
		if ( ! $retry ) {
			return __( 'New', 'vakanssi' );
		}

		$why = $this->multisite->kept_reason( $id );

		return sprintf(
			/* translators: %s: why the site's data could not be fully removed. */
			__( 'Could not be fully removed: %s', 'vakanssi' ),
			self::reason_text( $why['reason'], $why['path'], $why['missing'] )
		);
	}

	/**
	 * Plain words for a reason ({@see Multisite::kept_reason()}, a purge's `kept` entry).
	 *
	 * @param string $reason  Reason key.
	 * @param string $path    Path shown with it.
	 * @param int    $missing Named files found nowhere.
	 * @return string
	 */
	private static function reason_text( $reason, $path, $missing ) {
		$path = self::isolate( $path );
		if ( ProtectedStorage::OUTCOME_PARTIAL === $reason ) {
			return '' !== $path
				/* translators: %s: path of a file or folder still on the server. */
				? sprintf( __( 'some files could not be deleted. Still on the server: %s', 'vakanssi' ), $path )
				: __( 'some files could not be deleted.', 'vakanssi' );
		}
		if ( 'guards' === $reason ) {
			return sprintf(
				/* translators: %s: folder path. */
				__( 'only Vakanssi\'s own marker files are left in %s. Removing it again tries to delete them and then its list of CV files.', 'vakanssi' ),
				$path
			);
		}
		if ( 'guards_stuck' === $reason ) {
			return sprintf(
				/* translators: %s: folder path. */
				__( 'only Vakanssi\'s own marker files are left in %s, and the web server cannot delete them. Delete that folder by hand, or stop tracking these files.', 'vakanssi' ),
				$path
			);
		}
		if ( 'unreadable' === $reason ) {
			return __( 'Vakanssi could not read its list of CV files from the database, so it could not be checked.', 'vakanssi' );
		}
		if ( 'missing' === $reason ) {
			return sprintf(
				/* translators: %d: number of CV files. */
				_n( '%d CV file it lists is not in any folder Vakanssi knows.', '%d CV files it lists are not in any folder Vakanssi knows.', $missing, 'vakanssi' ),
				$missing
			);
		}
		if ( ProtectedStorage::OUTCOME_UNKNOWN === $reason ) {
			return '' !== $path
				/* translators: %s: path of a folder or file. */
				? sprintf( __( 'Vakanssi could not check %s.', 'vakanssi' ), $path )
				: __( 'where its CV files were stored cannot be worked out from this site.', 'vakanssi' );
		}

		return __( 'nothing is left in its folders now; removing it again deletes its list of CV files.', 'vakanssi' );
	}

	/**
	 * Mark a path for direction isolation: printed inside <bdi> (as other
	 * Vakanssi screens print a value inside a sentence), so a left-to-right
	 * path reads correctly in a right-to-left sentence. The marks are put in
	 * after the sentence is translated and swapped for <bdi> after it is
	 * escaped ({@see html()}).
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function isolate( $path ) {
		$path = str_replace( array( "\x01", "\x02" ), '', (string) $path );

		return '' === $path ? '' : "\x01" . $path . "\x02";
	}

	/**
	 * Escape a line for HTML, then turn {@see isolate()} marks into <bdi>.
	 *
	 * @param string $text Plain text.
	 * @return string
	 */
	private static function html( $text ) {
		return str_replace( array( "\x01", "\x02" ), array( '<bdi>', '</bdi>' ), esc_html( (string) $text ) );
	}

	/**
	 * Print a nonce input for $action (no id attribute, so several forms on
	 * one page do not repeat one).
	 *
	 * @param string $action Nonce action.
	 * @return void
	 */
	private static function nonce_input( $action ) {
		echo '<input type="hidden" name="' . esc_attr( self::NONCE_FIELD ) . '" value="' . esc_attr( wp_create_nonce( $action ) ) . '" />';
	}

	/**
	 * Print a notice.
	 *
	 * @param string             $type  success|warning|error.
	 * @param array<int, string> $lines Plain-text lines.
	 * @return void
	 */
	private static function notice( $type, array $lines ) {
		// `inline` keeps core from moving it under the page title, so focus
		// set by the redirect's #vakanssi-orphans-result stays on it; the
		// role makes screen readers read it out.
		echo '<div id="vakanssi-orphans-result" class="notice notice-' . esc_attr( $type ) . ' inline" tabindex="-1" role="' . ( 'success' === $type ? 'status' : 'alert' ) . '">';
		foreach ( $lines as $line ) {
			echo '<p>' . wp_kses( self::html( $line ), array( 'bdi' => array() ) ) . '</p>';
		}
		echo '</div>';
	}

	// Pointers elsewhere.

	/**
	 * How many deleted sites left data, for this user.
	 *
	 * @return array{error: bool, count: int}|null Null when they may not see it.
	 */
	public function status_for_current_user() {
		if ( ! Multisite::can_manage_orphans() ) {
			return null;
		}
		$found = $this->multisite->orphaned_sites( false );

		return array(
			'error' => (bool) $found['error'],
			'count' => count( $found['sites'] ),
		);
	}

	/**
	 * The sentence the notice and Site Health share.
	 *
	 * @param int $count Number of deleted sites.
	 * @return string
	 */
	public static function headline( $count ) {
		return sprintf(
			/* translators: %d: number of deleted sites. */
			_n( 'Data from %d deleted site is still stored.', 'Data from %d deleted sites is still stored.', $count, 'vakanssi' ),
			$count
		);
	}

	/**
	 * The network admin notice, on the network Dashboard and Sites screens
	 * only (detection lists tables; it does not run on every network page).
	 * Shown while leftovers exist; gone once they are removed.
	 *
	 * @return void
	 */
	public function network_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( (string) $screen->id, array( 'dashboard-network', 'sites-network' ), true ) ) {
			return;
		}
		if ( ! Multisite::can_manage_orphans() ) {
			return;
		}

		$found = $this->multisite->orphaned_sites( false );
		if ( $found['error'] || array() === $found['sites'] ) {
			return;
		}

		$url = add_query_arg(
			array(
				'page' => Admin::MENU_SLUG . '-tools',
				'tab'  => 'data',
			),
			get_admin_url( get_main_site_id(), 'admin.php' )
		);

		printf(
			'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html( self::headline( count( $found['sites'] ) ) ),
			esc_url( $url ),
			esc_html__( 'Review and remove it under Hiring → Tools → Data.', 'vakanssi' )
		);
	}

	/**
	 * The Tools > Status row: "Deleted sites: N", linking to Tools > Data.
	 *
	 * @param array{error: bool, count: int}|null $status From status_for_current_user().
	 * @return void
	 */
	public static function render_status_row( $status ) {
		if ( ! is_array( $status ) || ( ! $status['error'] && $status['count'] <= 0 ) ) {
			return;
		}

		printf(
			'<p class="vakanssi-status-note">%1$s<span>%2$s <a href="%3$s">%4$s</a></span></p>',
			wp_kses( SettingsUi::icon( 'info' ), \Vakanssi\Support\Svg::icons() ),
			esc_html(
				$status['error']
					? __( 'Deleted sites: could not be checked (database error).', 'vakanssi' )
					: sprintf(
						/* translators: %d: number of deleted sites whose data is still stored. */
						__( 'Deleted sites: %d', 'vakanssi' ),
						$status['count']
					)
			),
			esc_url( self::data_url() ),
			esc_html__( 'Review them under Tools → Data.', 'vakanssi' )
		);
	}
}
