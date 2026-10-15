<?php
/**
 * Rewrite-collision warning, one-click fix, and Site Health test.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Admin\Admin;
use Vakanssi\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Surfaces {@see PermalinkBase} conflicts to administrators.
 *
 * A conflicting claim on the job URL base means every job permalink 404s, so
 * this is treated as breakage, not a warning: an error notice on every admin
 * screen with a one-click switch to the first free base, a row in Site Health,
 * and a one-time info notice when activation auto-picked a base.
 */
final class PermalinkConflicts {

	/**
	 * admin-post action for the one-click fix.
	 */
	const ACTION = 'vakanssi_fix_permalink_base';

	/**
	 * Transient set by the Activator when it auto-selected a base.
	 */
	const AUTOSELECTED = 'vakanssi_permalink_autoselected';

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_notices', array( $this, 'conflict_notice' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_fix' ) );
		add_filter( 'site_status_tests', array( $this, 'site_health_tests' ) );
	}

	/**
	 * Warn when a foreign claim breaks job permalinks; confirm after a fix.
	 *
	 * @return void
	 */
	public function conflict_notice() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}

		// One-time confirmation after activation auto-picked a free base.
		$autoselected = get_transient( self::AUTOSELECTED );
		if ( is_string( $autoselected ) && '' !== $autoselected ) {
			delete_transient( self::AUTOSELECTED );
			printf(
				'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
				sprintf(
					/* translators: 1: chosen URL base, 2: default URL base. */
					esc_html__( 'Vakanssi set your job URLs to /%1$s/ because another plugin already uses /%2$s/. You can change this under Hiring → Settings.', 'vakanssi' ),
					esc_html( $autoselected ),
					esc_html( PermalinkBase::DEFAULT_BASE )
				)
			);
		}

		// Confirmation after the one-click fix. The redirect carries a fixed
		// code, never the base: the sentence names the base saved in the
		// settings, so a crafted link cannot put its own words in it.
		if ( isset( $_GET['vakanssi-permalink-fixed'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only confirmation.
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				sprintf(
					/* translators: %s: new URL base. */
					esc_html__( 'Job URLs now use /%s/. Permalinks have been refreshed.', 'vakanssi' ),
					esc_html( PermalinkBase::base() )
				)
			);
		}

		$conflicts = PermalinkBase::conflicts();
		if ( array() === $conflicts ) {
			return;
		}

		$base      = PermalinkBase::base();
		$free_base = PermalinkBase::first_free();
		$labels    = implode( ', ', wp_list_pluck( $conflicts, 'label' ) );
		$fix_url   = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION ), self::ACTION );

		?>
		<div class="notice notice-error">
			<p>
				<strong><?php esc_html_e( 'Vakanssi: your job links are broken.', 'vakanssi' ); ?></strong>
				<?php
				printf(
					/* translators: 1: conflicting plugin/page label(s), 2: URL base. */
					esc_html__( 'The “%1$s” plugin also uses the /%2$s/ URL base, so Vakanssi job pages return 404.', 'vakanssi' ),
					esc_html( $labels ),
					esc_html( $base )
				);
				?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $fix_url ); ?>">
					<?php
					printf(
						/* translators: %s: proposed URL base. */
						esc_html__( 'Switch job URLs to /%s/', 'vakanssi' ),
						esc_html( $free_base )
					);
					?>
				</a>
				<a class="button-link" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::MENU_SLUG . '-settings' ) ); ?>" style="margin-inline-start:8px">
					<?php esc_html_e( 'Choose a different base in Settings', 'vakanssi' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Switch the stored base to the first free candidate and flag a rewrite flush.
	 *
	 * Side-effect core of the one-click fix, kept separate from the admin-post
	 * wrapper so it is unit-testable (same pattern as the onboarding wizard).
	 * Writes through {@see Admin::update_settings_raw()} — not the Settings
	 * API — so sibling keys survive AND are not re-validated by the registered
	 * sanitizer (which would otherwise run on this update_option() call too,
	 * since it admin-post's rather than going through options.php).
	 *
	 * @return string The new base.
	 */
	public function fix_base() {
		$base = PermalinkBase::first_free();

		Admin::update_settings_raw( array( 'permalink_base' => $base ) );

		vakanssi_update_option( 'flush_rewrites', '1' );

		return $base;
	}

	/**
	 * admin-post handler for the one-click fix.
	 *
	 * @return void
	 */
	public function handle_fix() {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to change Vakanssi settings.', 'vakanssi' ) );
		}

		$this->fix_base();

		$referer  = wp_get_referer();
		$redirect = $referer ? $referer : admin_url( 'admin.php?page=' . Admin::MENU_SLUG );
		wp_safe_redirect( add_query_arg( 'vakanssi-permalink-fixed', '1', $redirect ) );
		exit;
	}

	/**
	 * Register the Site Health direct test.
	 *
	 * @param array<string, array<string, mixed>> $tests Site Health tests.
	 * @return array<string, array<string, mixed>>
	 */
	public function site_health_tests( $tests ) {
		$tests['direct']['vakanssi_permalink_base'] = array(
			'label' => __( 'Vakanssi job URLs are unique', 'vakanssi' ),
			'test'  => array( $this, 'site_health_result' ),
		);

		return $tests;
	}

	/**
	 * Site Health test result for the job URL base.
	 *
	 * @return array<string, mixed>
	 */
	public function site_health_result() {
		$base      = PermalinkBase::base();
		$conflicts = PermalinkBase::conflicts( $base );
		$badge     = array(
			'label' => __( 'Vakanssi', 'vakanssi' ),
			'color' => 'blue',
		);

		if ( array() === $conflicts ) {
			return array(
				'label'       => __( 'Vakanssi job URLs are unique', 'vakanssi' ),
				'status'      => 'good',
				'badge'       => $badge,
				'description' => sprintf(
					'<p>%s</p>',
					sprintf(
						/* translators: %s: URL base. */
						esc_html__( 'Nothing else on this site claims the /%s/ URL base, so job links resolve correctly.', 'vakanssi' ),
						esc_html( $base )
					)
				),
				'test'        => 'vakanssi_permalink_base',
			);
		}

		return array(
			'label'       => __( 'Vakanssi job URLs conflict with another plugin', 'vakanssi' ),
			'status'      => 'critical',
			'badge'       => $badge,
			'description' => sprintf(
				'<p>%s</p>',
				sprintf(
					/* translators: 1: conflicting label(s), 2: URL base. */
					esc_html__( '“%1$s” also uses the /%2$s/ URL base, so Vakanssi job pages return 404. Change the job URL base in Hiring → Settings.', 'vakanssi' ),
					esc_html( implode( ', ', wp_list_pluck( $conflicts, 'label' ) ) ),
					esc_html( $base )
				)
			),
			'actions'     => sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( admin_url( 'admin.php?page=' . Admin::MENU_SLUG . '-settings' ) ),
				esc_html__( 'Change the job URL base', 'vakanssi' )
			),
			'test'        => 'vakanssi_permalink_base',
		);
	}
}
