<?php
/**
 * Email settings admin page.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Email;

use Vakanssi\Admin\SettingsUi;
use Vakanssi\Core\Branding;
use Vakanssi\Security\Capabilities;
use Vakanssi\Security\Sanitizer;
use Vakanssi\Support\EmailInput;
use Vakanssi\Support\Svg;
use Vakanssi\Support\SanitizeOnce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Emails" screen under the Hiring menu: sender identity, the recruiter
 * notification address, and per-template enable/subject/body controls.
 */
class EmailSettingsPage {

	const SLUG  = 'vakanssi-emails';
	const GROUP = 'vakanssi_email_group';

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
				'id'         => 'emails',
				'label'      => __( 'Emails', 'vakanssi' ),
				'capability' => Capabilities::MANAGE_SETTINGS,
				'priority'   => 30,
				'render'     => array( $this, 'render_tab' ),
			)
		);
	}

	/**
	 * Register the setting + sanitizer.
	 *
	 * @return void
	 */
	public function settings() {
		\Vakanssi\Admin\SettingsRegistry::let_settings_managers_save( self::GROUP );
		register_setting(
			self::GROUP,
			EmailTemplates::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Sanitize the submitted settings.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	public function sanitize( $input ) {
		// WordPress can run this twice on the option's first save, the second
		// time on its own output ({@see SanitizeOnce}).
		if ( SanitizeOnce::is_repeat( EmailTemplates::OPTION, $input ) ) {
			return $input;
		}

		return SanitizeOnce::remember( EmailTemplates::OPTION, $this->sanitize_input( $input ) );
	}

	/**
	 * Sanitize one form submission.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	private function sanitize_input( $input ) {
		$input = is_array( $input ) ? $input : array();
		$out   = array();

		$out['from_name'] = isset( $input['from_name'] ) ? Sanitizer::text( $input['from_name'] ) : '';

		// Addresses are validated, not merely sanitised: `sanitize_email()` edits
		// what it is given and hands back something `is_email()` accepts, so a
		// mistyped sender used to be stored (and mailed from) at a slightly
		// different address than the one the admin typed, reported as saved.
		// A rejected value keeps whatever was stored before and says so.
		$stored = (array) get_option( EmailTemplates::OPTION, array() );
		foreach ( array(
			'from_email'   => __( 'From address', 'vakanssi' ),
			'reply_to'     => __( 'Reply-To address', 'vakanssi' ),
			'notify_email' => __( 'New application notifications address', 'vakanssi' ),
		) as $field => $label ) {
			$value = isset( $input[ $field ] ) ? EmailInput::validated_or_blank( $input[ $field ] ) : '';

			if ( null === $value ) {
				$out[ $field ] = isset( $stored[ $field ] ) ? (string) $stored[ $field ] : '';
				add_settings_error(
					EmailTemplates::OPTION,
					'vakanssi_email_' . $field,
					sprintf(
						/* translators: %s: name of the email settings field, e.g. "From address". */
						__( '%s is not a valid email address, so it was left unchanged.', 'vakanssi' ),
						$label
					)
				);
				continue;
			}

			$out[ $field ] = $value;
		}

		// Branding: the header logo toggle. The brand color stored in this
		// option is edited under Settings → General (Admin::save_brand_color()),
		// so this form never takes it from the input, not even from a stale tab
		// that still posts the old field: it carries the stored value through.
		$out['show_logo'] = ! empty( $input['show_logo'] );
		if ( isset( $stored['accent_color'] ) && null !== Branding::normalize_hex( (string) $stored['accent_color'] ) ) {
			$out['accent_color'] = (string) $stored['accent_color'];
		}

		$labels = $this->labels();
		foreach ( array_keys( EmailTemplates::defaults() ) as $key ) {
			$tpl         = isset( $input[ $key ] ) && is_array( $input[ $key ] ) ? $input[ $key ] : array();
			$out[ $key ] = array(
				'enabled' => ! empty( $tpl['enabled'] ),
				'subject' => isset( $tpl['subject'] ) ? Sanitizer::text( $tpl['subject'] ) : '',
				'body'    => isset( $tpl['body'] ) ? sanitize_textarea_field( $tpl['body'] ) : '',
			);

			// A tag nothing fills is left out of the email when it is sent
			// (EmailTemplates::merge()), so say so now, while the person who
			// typed it is looking. A warning, never a refusal: the template is
			// saved exactly as typed.
			$unknown = EmailTemplates::unknown_tags( $out[ $key ]['subject'] . "\n" . $out[ $key ]['body'] );
			if ( array() !== $unknown ) {
				add_settings_error(
					EmailTemplates::OPTION,
					'vakanssi_email_unknown_tags_' . $key,
					EmailTemplates::unknown_tags_warning( isset( $labels[ $key ] ) ? $labels[ $key ] : $key, $unknown ),
					'warning'
				);
			}
		}

		return $out;
	}

	/**
	 * Template names as this screen shows them.
	 *
	 * @return array<string, string>
	 */
	private function labels() {
		return array(
			'confirmation'           => __( 'Applicant confirmation', 'vakanssi' ),
			'reject'                 => __( 'Rejection', 'vakanssi' ),
			'offer'                  => __( 'Offer / hired', 'vakanssi' ),
			'recruiter_notification' => __( 'Recruiter notification', 'vakanssi' ),
		);
	}

	/**
	 * Render the settings page.
	 *
	 * @return void
	 */
	public function render_tab() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		$settings  = (array) get_option( EmailTemplates::OPTION, array() );
		$templates = new EmailTemplates();
		$labels    = $this->labels();
		$subtitles = array(
			'confirmation'           => __( 'Sent automatically when a candidate applies', 'vakanssi' ),
			'reject'                 => __( 'Sent when you reject a candidate', 'vakanssi' ),
			'offer'                  => __( 'Off by default', 'vakanssi' ),
			'recruiter_notification' => __( 'Internal, sent to your team', 'vakanssi' ),
		);
		$tags      = array(
			'first_name'      => __( 'The candidate\'s first name.', 'vakanssi' ),
			'last_name'       => __( 'The candidate\'s last name.', 'vakanssi' ),
			'full_name'       => __( 'The candidate\'s full name.', 'vakanssi' ),
			'job_title'       => __( 'The title of the job applied for.', 'vakanssi' ),
			'company'         => __( 'Your company name, set in Settings → General (defaults to the site title).', 'vakanssi' ),
			'stage'           => __( 'The hiring stage the candidate moved to.', 'vakanssi' ),
			'site_name'       => __( 'Your site title.', 'vakanssi' ),
			'candidate_email' => __( 'The candidate\'s email address.', 'vakanssi' ),
			'candidate_phone' => __( 'The candidate\'s phone number.', 'vakanssi' ),
			'application_url' => __( 'Link to the application in Vakanssi. Team notification only; blank in candidate emails.', 'vakanssi' ),
			'source'          => __( 'Where the application came from, including anything a recruiter typed there. Team notification only; blank in candidate emails.', 'vakanssi' ),
		);
		$option    = EmailTemplates::OPTION;

		echo '<p class="hp-set-intro">' . esc_html__( 'Sender identity, the recruiter notification address, and the email templates sent to candidates.', 'vakanssi' ) . '</p>';
		echo '<form method="post" action="options.php">';
		settings_fields( self::GROUP );

		SettingsUi::grid_open();

		// Sender.
		SettingsUi::card_open( 'mail', __( 'Sender', 'vakanssi' ), __( 'Who candidate emails come from.', 'vakanssi' ), '', '', 'sender', 'guide/emails#who-your-emails-come-from' );
		SettingsUi::row(
			__( 'From name', 'vakanssi' ),
			static function () use ( $option, $settings ) {
				printf(
					'<input type="text" id="vakanssi-email-from-name" class="regular-text" name="%s[from_name]" value="%s" placeholder="%s" />',
					esc_attr( $option ),
					esc_attr( isset( $settings['from_name'] ) ? $settings['from_name'] : '' ),
					esc_attr( get_bloginfo( 'name' ) )
				);
			},
			'',
			'vakanssi-email-from-name'
		);
		SettingsUi::row(
			__( 'From email', 'vakanssi' ),
			static function () use ( $option, $settings ) {
				printf(
					'<input type="email" id="vakanssi-email-from-email" class="regular-text" name="%s[from_email]" value="%s" placeholder="%s" />',
					esc_attr( $option ),
					esc_attr( isset( $settings['from_email'] ) ? $settings['from_email'] : '' ),
					esc_attr( get_option( 'admin_email' ) )
				);
			},
			'',
			'vakanssi-email-from-email'
		);
		SettingsUi::row(
			__( 'Reply-to', 'vakanssi' ),
			static function () use ( $option, $settings ) {
				printf(
					'<input type="email" id="vakanssi-email-reply-to" class="regular-text" name="%s[reply_to]" value="%s" />',
					esc_attr( $option ),
					esc_attr( isset( $settings['reply_to'] ) ? $settings['reply_to'] : '' )
				);
			},
			'',
			'vakanssi-email-reply-to'
		);
		SettingsUi::card_close();

		// Branding: the header logo toggle. The logo and the brand color
		// themselves are set under General → Company.
		$show_logo = ! isset( $settings['show_logo'] ) || (bool) $settings['show_logo'];

		SettingsUi::card_open( 'palette', __( 'Branding', 'vakanssi' ), __( 'The logo and brand color at the top of every candidate email. Both are set in Settings → General.', 'vakanssi' ), '', '', 'branding', 'guide/emails#branding' );
		SettingsUi::row(
			__( 'Show logo in emails', 'vakanssi' ),
			static function () use ( $option, $show_logo ) {
				printf(
					'<label><input type="checkbox" name="%s[show_logo]" value="1" %s aria-label="%s" /></label>',
					esc_attr( $option ),
					checked( $show_logo, true, false ),
					esc_attr__( 'Show logo in emails', 'vakanssi' )
				);
				echo '<p class="description">' . esc_html__( 'Turn off for plainer, more personal messages.', 'vakanssi' ) . '</p>';
			},
			'is-toggle'
		);
		SettingsUi::row(
			__( 'Brand color', 'vakanssi' ),
			static function () {
				$pointer = sprintf(
					/* translators: 1: opening link to Settings > General, 2: closing link. */
					esc_html__( 'Emails use your brand color from %1$sGeneral%2$s.', 'vakanssi' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=vakanssi-settings&tab=general#card-company' ) ) . '">',
					'</a>'
				);
				echo '<p class="description">' . wp_kses( $pointer, array( 'a' => array( 'href' => true ) ) ) . '</p>';
			}
		);
		SettingsUi::card_close();

		// Notifications + merge tags.
		SettingsUi::card_open( 'inbox', __( 'Notifications & merge tags', 'vakanssi' ), __( 'Where recruiter alerts land, plus the tags you can drop into a template.', 'vakanssi' ), 'is-wide', '', 'notifications', 'guide/emails#personalization-tags' );
		SettingsUi::row(
			__( 'Notify recruiter at', 'vakanssi' ),
			static function () use ( $option, $settings ) {
				printf(
					'<input type="email" id="vakanssi-email-notify" class="regular-text" name="%s[notify_email]" value="%s" placeholder="%s" />',
					esc_attr( $option ),
					esc_attr( isset( $settings['notify_email'] ) ? $settings['notify_email'] : '' ),
					esc_attr( get_option( 'admin_email' ) )
				);
				echo '<p class="description">' . esc_html__( 'Gets a notification for each new application. Defaults to the site admin email.', 'vakanssi' ) . '</p>';
			},
			'',
			'vakanssi-email-notify'
		);
		SettingsUi::row(
			__( 'Available merge tags', 'vakanssi' ),
			static function () use ( $tags ) {
				SettingsUi::merge_tags( $tags );
			},
			'is-stack'
		);
		SettingsUi::card_close();

		// Templates (collapsible editors), full width.
		SettingsUi::card_open( 'doc', __( 'Templates', 'vakanssi' ), __( 'Expand an email to edit its on/off switch, subject, and body.', 'vakanssi' ), 'is-wide', '', 'templates', 'guide/emails#the-four-templates' );
		foreach ( $labels as $key => $label ) {
			$tpl      = $templates->get( $key );
			$subtitle = isset( $subtitles[ $key ] ) ? $subtitles[ $key ] : '';
			$enabled  = ! empty( $tpl['enabled'] );

			echo '<details class="hp-set-tpl"' . ( 'confirmation' === $key ? ' open' : '' ) . '>';
			echo '<summary>';
			printf( '<span class="hp-set-tpl__name">%s</span>', esc_html( $label ) );
			if ( '' !== $subtitle ) {
				printf( '<span class="hp-set-tpl__sub">%s</span>', esc_html( $subtitle ) );
			}
			printf(
				'<span class="hp-set-badge %1$s">%2$s</span>',
				$enabled ? 'is-ok' : 'is-free',
				$enabled ? esc_html__( 'On', 'vakanssi' ) : esc_html__( 'Off', 'vakanssi' )
			);
			echo '<span class="hp-set-tpl__chev">' . wp_kses( SettingsUi::icon( 'chev' ), Svg::icons() ) . '</span>';
			echo '</summary>';
			echo '<div class="hp-set-tpl__body">';

			SettingsUi::row(
				__( 'Send this email', 'vakanssi' ),
				static function () use ( $option, $key, $enabled ) {
					printf(
						'<label><input type="checkbox" name="%s[%s][enabled]" value="1" %s aria-label="%s" /></label>',
						esc_attr( $option ),
						esc_attr( $key ),
						checked( $enabled, true, false ),
						esc_attr__( 'Send this email', 'vakanssi' )
					);
				},
				'is-toggle'
			);
			SettingsUi::row(
				__( 'Subject', 'vakanssi' ),
				static function () use ( $option, $key, $tpl ) {
					printf(
						'<input type="text" id="vakanssi-email-%s-subject" class="large-text" name="%s[%s][subject]" value="%s" />',
						esc_attr( $key ),
						esc_attr( $option ),
						esc_attr( $key ),
						esc_attr( $tpl['subject'] )
					);
				},
				'is-stack',
				'vakanssi-email-' . $key . '-subject'
			);
			SettingsUi::row(
				__( 'Body', 'vakanssi' ),
				static function () use ( $option, $key, $tpl ) {
					printf(
						'<textarea id="vakanssi-email-%s-body" class="large-text" rows="8" name="%s[%s][body]">%s</textarea>',
						esc_attr( $key ),
						esc_attr( $option ),
						esc_attr( $key ),
						esc_textarea( $tpl['body'] )
					);
				},
				'is-stack',
				'vakanssi-email-' . $key . '-body'
			);

			echo '</div></details>';
		}
		SettingsUi::card_close();

		SettingsUi::grid_close();

		SettingsUi::savebar();
		echo '</form>';
	}
}
