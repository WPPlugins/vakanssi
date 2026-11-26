<?php
/**
 * Interview settings screen.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Interviews;

use Vakanssi\Admin\SettingsUi;
use Vakanssi\Security\Capabilities;
use Vakanssi\Support\SanitizeOnce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Interviews" screen under the Hiring menu: default interview length, mode, and
 * the interview-type presets offered in the candidate drawer. A plain tab:
 * recruiter-driven interview scheduling ships in the Interviews module.
 */
final class InterviewSettingsPage {

	const SLUG  = 'vakanssi-scheduling';
	const GROUP = 'vakanssi_scheduling_group';

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'vakanssi/settings/tabs', array( $this, 'register_tab' ) );
		add_action( 'admin_init', array( $this, 'settings' ) );
	}

	/**
	 * Contribute this module's settings tab.
	 *
	 * @param \Vakanssi\Admin\SettingsRegistry $registry Tab registry.
	 * @return void
	 */
	public function register_tab( $registry ) {
		$registry->add(
			array(
				'id'         => 'interviews',
				'label'      => __( 'Interviews', 'vakanssi' ),
				'capability' => Capabilities::MANAGE_SETTINGS,
				'priority'   => 40,
				'render'     => array( $this, 'render_tab' ),
			)
		);
	}

	/**
	 * Register the settings option + sanitizer.
	 *
	 * @return void
	 */
	public function settings() {
		\Vakanssi\Admin\SettingsRegistry::let_settings_managers_save( self::GROUP );
		register_setting(
			self::GROUP,
			InterviewSettings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				// No type names here: this runs on every admin request, and
				// building them switches to the site language and back, which
				// re-registers core's post types (support removed on `init`
				// comes back). current() fills the types when the list is empty.
				'default'           => array(
					'duration' => InterviewSettings::DEFAULT_DURATION,
					'mode'     => InterviewSettings::DEFAULT_MODE,
					'types'    => array(),
				),
			)
		);
	}

	/**
	 * Convert the form input into normalised settings.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	public function sanitize( $input ) {
		// WordPress can run this twice on the option's first save, the second
		// time on its own output ({@see SanitizeOnce}).
		if ( SanitizeOnce::is_repeat( InterviewSettings::OPTION, $input ) ) {
			return $input;
		}

		return SanitizeOnce::remember( InterviewSettings::OPTION, $this->sanitize_input( $input ) );
	}

	/**
	 * Sanitize one form submission.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	private function sanitize_input( $input ) {
		$input = is_array( $input ) ? $input : array();

		$types = array();
		if ( isset( $input['types'] ) ) {
			foreach ( preg_split( '/\r\n|\r|\n/', (string) $input['types'] ) as $line ) {
				$line = sanitize_text_field( trim( $line ) );
				if ( '' !== $line ) {
					$types[] = $line;
				}
			}
		}

		return InterviewSettings::normalize(
			array(
				'duration' => isset( $input['duration'] ) ? (int) $input['duration'] : 45,
				'mode'     => isset( $input['mode'] ) ? sanitize_key( $input['mode'] ) : 'video',
				'types'    => $types,
			)
		);
	}

	/**
	 * Render the settings screen.
	 *
	 * @return void
	 */
	public function render_tab() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		echo '<p class="hp-set-intro">' . esc_html__( 'Defaults for interviews scheduled from the candidate drawer.', 'vakanssi' ) . '</p>';
		echo '<form method="post" action="options.php">';
		settings_fields( self::GROUP );
		$this->render_fields();
		SettingsUi::savebar();
		echo '</form>';
	}

	/**
	 * Render just the settings cards (no form wrapper) — split out so the fields
	 * can be reused independently of the surrounding form.
	 *
	 * @return void
	 */
	public function render_fields() {
		$settings = InterviewSettings::current();
		$types    = implode( "\n", $settings['types'] );
		$option   = InterviewSettings::OPTION;
		$modes    = array(
			'video'  => __( 'Video call', 'vakanssi' ),
			'phone'  => __( 'Phone', 'vakanssi' ),
			'onsite' => __( 'Onsite', 'vakanssi' ),
		);

		SettingsUi::grid_open();

		SettingsUi::card_open( 'calendar', __( 'Interview defaults', 'vakanssi' ), __( 'Pre-filled when you schedule; change any of them per interview.', 'vakanssi' ), '', '', 'interview-defaults', 'guide/interviews#set-your-interview-defaults' );
		SettingsUi::row(
			__( 'Default length (minutes)', 'vakanssi' ),
			static function () use ( $option, $settings ) {
				printf(
					'<input type="number" id="vakanssi-interviews-duration" min="5" max="480" class="small-text" name="%s[duration]" value="%s" />',
					esc_attr( $option ),
					esc_attr( (string) $settings['duration'] )
				);
			},
			'',
			'vakanssi-interviews-duration'
		);
		SettingsUi::row(
			__( 'Default mode', 'vakanssi' ),
			static function () use ( $option, $settings, $modes ) {
				echo '<select id="vakanssi-interviews-mode" name="' . esc_attr( $option ) . '[mode]">';
				foreach ( $modes as $value => $label ) {
					printf(
						'<option value="%s" %s>%s</option>',
						esc_attr( $value ),
						selected( $settings['mode'], $value, false ),
						esc_html( $label )
					);
				}
				echo '</select>';
				echo '<p class="description">' . esc_html__( 'Pre-selected when scheduling a new interview.', 'vakanssi' ) . '</p>';
			},
			'',
			'vakanssi-interviews-mode'
		);
		SettingsUi::row(
			__( 'Interview types', 'vakanssi' ),
			static function () use ( $option, $types ) {
				// No `code` class: WP core forces .code { direction: ltr } (rtl:ignore),
				// which would pin this natural-language list LTR on RTL (Hebrew) sites.
				// It's content, not code, so it inherits the admin direction.
				printf(
					'<textarea id="vakanssi-interviews-types" class="large-text" rows="6" name="%s[types]">%s</textarea>',
					esc_attr( $option ),
					esc_textarea( $types )
				);
				echo '<p class="description">' . esc_html__( 'One per line, e.g. Phone screen, Technical interview, Onsite.', 'vakanssi' ) . '</p>';
			},
			'is-stack',
			'vakanssi-interviews-types'
		);
		SettingsUi::card_close();

		SettingsUi::card_open( 'clock', __( 'How invites reach candidates', 'vakanssi' ), '', '', '', 'interview-invites', 'guide/interviews#what-happens-when-you-schedule' );
		echo '<p class="hp-set-text">' . esc_html__( 'Invites go out as calendar events (.ics) that open in Google, Outlook, and Apple Calendar; candidates accept or decline from the email. Two-way calendar sync is planned for a later release.', 'vakanssi' ) . '</p>';
		SettingsUi::card_close();

		SettingsUi::grid_close();
	}
}
