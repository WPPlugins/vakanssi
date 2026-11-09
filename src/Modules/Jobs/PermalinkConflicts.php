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
	 * Transient holding the base Vakanssi moved job URLs to, after the base
	 * they were on clashed with something else. Set by the Activator (a clash
	 * on the default base) and by the setup wizard (a clash on the current
	 * base); read here and by the wizard's Welcome step.
	 */
	const AUTOSELECTED = 'vakanssi_permalink_autoselected';

	/**
	 * Companion transient: the base that clashed. A separate key rather than
	 * an array in {@see AUTOSELECTED}, because every reader of that one treats
	 * it as a string. A transient from before this key existed has no
	 * companion, and the notice then names no base rather than guess one.
	 */
	const AUTOSELECTED_FROM = 'vakanssi_permalink_autoselected_from';

	/**
	 * Record that job URLs moved from a clashing base to a free one.
	 *
	 * @param string $chosen  The base job URLs now use.
	 * @param string $clashed The base that was taken.
	 * @param int    $ttl     Seconds to keep the message.
	 * @return void
	 */
	public static function remember_autoselected( $chosen, $clashed, $ttl ) {
		set_transient( self::AUTOSELECTED, (string) $chosen, $ttl );
		set_transient( self::AUTOSELECTED_FROM, (string) $clashed, $ttl );
	}

	/**
	 * Drop the "we moved your job URLs" message once it has been shown.
	 *
	 * @return void
	 */
	public static function forget_autoselected() {
		delete_transient( self::AUTOSELECTED );
		delete_transient( self::AUTOSELECTED_FROM );
	}

	/**
	 * The base that clashed before the last automatic move, or '' when not
	 * recorded (a transient written by an older version).
	 *
	 * @return string
	 */
	public static function autoselected_from() {
		$from = get_transient( self::AUTOSELECTED_FROM );

		return is_string( $from ) ? sanitize_title( $from ) : '';
	}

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

		// One-time confirmation after an automatic move to a free base.
		$autoselected = get_transient( self::AUTOSELECTED );
		if ( is_string( $autoselected ) && '' !== $autoselected ) {
			$from = self::autoselected_from();
			self::forget_autoselected();
			// Name the base that actually clashed (activation: the default;
			// the wizard: whatever the site was on), and look again at what
			// holds it now.
			$held_by = '' === $from ? '' : self::describe( PermalinkBase::conflicts( $from ) );
			if ( '' === $from ) {
				$reason = sprintf(
					/* translators: %s: chosen URL base. */
					__( 'Vakanssi set your job URLs to /%s/ because the URL base they used before was taken by something else on this site.', 'vakanssi' ),
					$autoselected
				);
			} elseif ( '' === $held_by ) {
				$reason = sprintf(
					/* translators: 1: chosen URL base, 2: the URL base that was taken. */
					__( 'Vakanssi set your job URLs to /%1$s/ because something else on this site was using /%2$s/.', 'vakanssi' ),
					$autoselected,
					$from
				);
			} else {
				$reason = sprintf(
					/* translators: 1: chosen URL base, 2: the URL base that was taken, 3: what uses it, e.g. the page “Jobs”. */
					__( 'Vakanssi set your job URLs to /%1$s/ because /%2$s/ is already used by %3$s.', 'vakanssi' ),
					$autoselected,
					$from,
					$held_by
				);
			}
			printf(
				'<div class="notice notice-info is-dismissible"><p>%s %s</p></div>',
				esc_html( $reason ),
				esc_html__( 'You can change this under Hiring → Settings.', 'vakanssi' )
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
		$fix_url   = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION ), self::ACTION );

		?>
		<div class="notice notice-error">
			<p>
				<strong><?php esc_html_e( 'Vakanssi: your job links are broken.', 'vakanssi' ); ?></strong>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: what uses the base, e.g. the page “Jobs”, 2: URL base. */
						__( 'The /%2$s/ URL base is already used by %1$s, so Vakanssi job pages return 404.', 'vakanssi' ),
						self::describe( $conflicts ),
						$base
					)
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
			wp_die( esc_html__( 'You are not allowed to change Vakanssi settings.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		$this->fix_base();

		$referer  = wp_get_referer();
		$redirect = $referer ? $referer : admin_url( 'admin.php?page=' . Admin::MENU_SLUG );
		wp_safe_redirect( add_query_arg( 'vakanssi-permalink-fixed', '1', $redirect ) );
		exit;
	}

	/**
	 * Name each foreign claim for what it is: a page, a post type or a
	 * taxonomy (see {@see PermalinkBase::conflicts()}), never "a plugin".
	 *
	 * @param array<int, array{type: string, id: string, label: string}> $conflicts Claims.
	 * Plain text: callers escape it for the place they print it.
	 *
	 * @return string A translated list such as: the page “Jobs” and the “Jobs” post type. Empty for no claims.
	 */
	public static function describe( array $conflicts ) {
		$names = array();
		foreach ( $conflicts as $conflict ) {
			$label = isset( $conflict['label'] ) ? trim( (string) $conflict['label'] ) : '';
			if ( '' === $label ) {
				// A page saved without a title: the same placeholder the job
				// screens use, not a pair of empty quotes.
				$label = __( '(no title)', 'vakanssi' );
			}
			$type = isset( $conflict['type'] ) ? (string) $conflict['type'] : '';
			if ( 'page' === $type ) {
				/* translators: %s: page title. */
				$names[] = sprintf( __( 'the page “%s”', 'vakanssi' ), $label );
			} elseif ( 'taxonomy' === $type ) {
				/* translators: %s: taxonomy name, e.g. “Job Categories”. */
				$names[] = sprintf( __( 'the “%s” taxonomy', 'vakanssi' ), $label );
			} else {
				/* translators: %s: post type name, e.g. “Jobs”. */
				$names[] = sprintf( __( 'the “%s” post type', 'vakanssi' ), $label );
			}
		}

		return array() === $names ? '' : wp_sprintf( '%l', $names );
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
			'label'       => __( 'Vakanssi job URLs are not unique', 'vakanssi' ),
			'status'      => 'critical',
			'badge'       => $badge,
			'description' => sprintf(
				'<p>%s</p>',
				sprintf(
					/* translators: 1: what uses the base, e.g. the page “Jobs”, 2: URL base. */
					esc_html__( 'The /%2$s/ URL base is already used by %1$s, so Vakanssi job pages return 404. Change the job URL base in Hiring → Settings.', 'vakanssi' ),
					esc_html( self::describe( $conflicts ) ),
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
