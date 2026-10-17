<?php
/**
 * Warnings for stored settings that are not in effect on this site.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Admin;

use Vakanssi\Modules\Intake\Spam\AntispamSettings;
use Vakanssi\Modules\Intake\Spam\SpamProviderResolver;
use Vakanssi\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tells a settings manager when a setting saved on this site says one thing
 * and the site does another, silently:
 *
 * - `spam_protection`: the saved anti-spam provider is not one this site can
 *   run, so the resolver falls back to no challenge at all
 *   ({@see SpamProviderResolver::active()}).
 * - `candidate_visibility`: a saved setting limits each staff member to the
 *   candidates assigned to them, but nothing on this site reads it, so every
 *   staff member can see every candidate.
 *
 * Shown on Vakanssi screens only, to holders of the settings capability.
 * Each warning can be dismissed per user and per site; the dismissal remembers
 * the state it was given for, so a different state shows the warning again.
 */
final class StoredSettingNotices {

	/**
	 * admin-post action (and nonce action) of the Dismiss link.
	 */
	const DISMISS_ACTION = 'vakanssi_dismiss_setting_notice';

	/**
	 * User meta: blog id => notice id => the state that was dismissed.
	 */
	const DISMISSED_META = 'vakanssi_dismissed_setting_notices';

	/**
	 * The option holding the stored visibility setting.
	 */
	const VISIBILITY_OPTION = 'vakanssi_collaboration';

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( $this, 'handle_dismiss' ) );
	}

	/**
	 * The warnings this copy of the plugin gives.
	 *
	 * @return string[]
	 */
	public static function checks() {
		$checks = array( 'spam_protection', 'candidate_visibility' );
		return $checks;
	}

	/**
	 * The warnings whose condition holds now: notice id => the state, a short
	 * string that changes when the stored setting changes.
	 *
	 * @return array<string, string>
	 */
	public static function current() {
		$out = array();
		foreach ( self::checks() as $id ) {
			$state = 'spam_protection' === $id ? self::unavailable_spam_provider() : self::unenforced_visibility();
			if ( '' !== $state ) {
				$out[ $id ] = $state;
			}
		}

		return $out;
	}

	/**
	 * The saved anti-spam provider id when this site cannot run it, else ''.
	 *
	 * @return string
	 */
	private static function unavailable_spam_provider() {
		// With the application form switched off there is no form to protect.
		if ( ! vakanssi_module_active( 'intake' ) ) {
			return '';
		}

		$stored   = get_option( AntispamSettings::OPTION, array() );
		$provider = is_array( $stored ) && isset( $stored['provider'] ) && is_string( $stored['provider'] ) ? $stored['provider'] : '';
		if ( '' === $provider || 'none' === $provider ) {
			return '';
		}

		return array_key_exists( $provider, SpamProviderResolver::registered() ) ? '' : $provider;
	}

	/**
	 * 'on' when the stored visibility setting limits staff to assigned
	 * candidates, else ''. Nothing on this site reads that setting.
	 *
	 * @return string
	 */
	private static function unenforced_visibility() {
		$stored = get_option( self::VISIBILITY_OPTION, array() );

		return is_array( $stored ) && ! empty( $stored['scope_assignments'] ) ? 'on' : '';
	}

	/**
	 * Print the warnings that hold and were not dismissed by this user.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, Admin::MENU_SLUG ) ) {
			return;
		}

		$dismissed = self::dismissed( get_current_user_id() );
		foreach ( self::current() as $id => $state ) {
			if ( isset( $dismissed[ $id ] ) && $dismissed[ $id ] === $state ) {
				continue;
			}
			$this->print_notice( $id );
		}
	}

	/**
	 * Print one warning.
	 *
	 * @param string $id Notice id.
	 * @return void
	 */
	private function print_notice( $id ) {
		if ( 'spam_protection' === $id ) {
			$heading = __( 'Vakanssi: application forms are running without an anti-spam challenge.', 'vakanssi' );
			$body    = __( 'The anti-spam provider saved in your settings is not available on this site, so no challenge is shown or checked. The built-in honeypot, time-trap and rate limiting still run. Choose an available provider, or None, and save.', 'vakanssi' );
			$link    = admin_url( 'admin.php?page=' . Admin::MENU_SLUG . '-settings&tab=application#card-anti-spam' );
			$label   = __( 'Open anti-spam settings', 'vakanssi' );
		} else {
			$heading = __( 'Vakanssi: a saved candidate visibility setting is not in effect.', 'vakanssi' );
			$body    = __( 'This site\'s settings say each staff member should see only the candidates assigned to them, but nothing on this site enforces that, so every staff member can see every candidate. If that is what you intend, dismiss this notice; otherwise review who has a hiring role under Users.', 'vakanssi' );
			// Only for someone who can open the Users screen: a role that
			// manages these settings without listing users would get a
			// permission error there.
			$link  = current_user_can( 'list_users' ) ? admin_url( 'users.php' ) : '';
			$label = __( 'Review users', 'vakanssi' );
		}

		$dismiss = wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::DISMISS_ACTION,
					'notice' => $id,
				),
				admin_url( 'admin-post.php' )
			),
			self::DISMISS_ACTION
		);

		printf(
			'<div class="notice notice-warning" id="%1$s"><p><strong>%2$s</strong> %3$s</p><p>',
			esc_attr( 'vakanssi-setting-notice-' . $id ),
			esc_html( $heading ),
			esc_html( $body )
		);
		if ( '' !== $link ) {
			printf( '<a class="button" href="%1$s">%2$s</a> ', esc_url( $link ), esc_html( $label ) );
		}
		printf(
			'<a class="button-link" href="%1$s">%2$s</a></p></div>',
			esc_url( $dismiss ),
			esc_html__( 'Dismiss', 'vakanssi' )
		);
	}

	/**
	 * admin-post handler for the Dismiss link: remember, for this user on this
	 * site, the state the warning showed for.
	 *
	 * @return void
	 */
	public function handle_dismiss() {
		check_admin_referer( self::DISMISS_ACTION );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		$id      = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';
		$current = self::current();
		if ( isset( $current[ $id ] ) ) {
			self::dismiss( get_current_user_id(), $id, $current[ $id ] );
		}

		$referer = wp_get_referer();
		wp_safe_redirect( $referer ? $referer : admin_url( 'admin.php?page=' . Admin::MENU_SLUG ) );
		exit;
	}

	/**
	 * Record a dismissal.
	 *
	 * @param int    $user_id User id.
	 * @param string $id      Notice id.
	 * @param string $state   The state dismissed.
	 * @return void
	 */
	public static function dismiss( $user_id, $id, $state ) {
		$all = get_user_meta( (int) $user_id, self::DISMISSED_META, true );
		$all = is_array( $all ) ? $all : array();

		$blog = (string) get_current_blog_id();
		$mine = isset( $all[ $blog ] ) && is_array( $all[ $blog ] ) ? $all[ $blog ] : array();

		$mine[ (string) $id ] = (string) $state;
		$all[ $blog ]         = $mine;

		update_user_meta( (int) $user_id, self::DISMISSED_META, $all );
	}

	/**
	 * A user's dismissals on this site: notice id => state.
	 *
	 * @param int $user_id User id.
	 * @return array<string, string>
	 */
	private static function dismissed( $user_id ) {
		$all  = get_user_meta( (int) $user_id, self::DISMISSED_META, true );
		$blog = (string) get_current_blog_id();

		return is_array( $all ) && isset( $all[ $blog ] ) && is_array( $all[ $blog ] ) ? $all[ $blog ] : array();
	}
}
