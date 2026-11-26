<?php
/**
 * "Application form" settings screen: apply-form fields + anti-spam.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Intake\Spam;

use Vakanssi\Admin\SettingsUi;
use Vakanssi\Security\Capabilities;
use Vakanssi\Support\SanitizeOnce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Application form" settings tab: everything about the public apply form on
 * one screen — the Application form card (CV uploads, applicant profile
 * fields, visitor IP source; stored in `vakanssi_settings` and rendered via
 * {@see \Vakanssi\Admin\Admin::render_application_form_card()}), followed by
 * the anti-spam challenge provider (none, or a registered CAPTCHA adapter)
 * and its keys. Always visible: the built-in honeypot/time-trap/rate-limit
 * baseline and the Cloudflare Turnstile provider are always there. A provider
 * registered through the `vakanssi/intake/spam_providers` filter joins the
 * same provider list and gets a card of its own.
 */
final class AntispamSettingsPage {

	const SLUG = 'vakanssi-antispam';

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
				// Renamed from 'spam' — old &tab=spam links are aliased in
				// Admin::render_settings().
				'id'         => 'application',
				'label'      => __( 'Application form', 'vakanssi' ),
				'capability' => Capabilities::MANAGE_SETTINGS,
				'priority'   => 25,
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
		// Registered into the shared settings group so the Application form
		// tab's single form saves this option and the `vakanssi_settings`
		// fields in one submit. options.php then also passes null for this
		// option on every OTHER tab's save in the group — sanitize() guards.
		\Vakanssi\Admin\SettingsRegistry::let_settings_managers_save( \Vakanssi\Admin\Admin::SETTINGS_GROUP );
		register_setting(
			\Vakanssi\Admin\Admin::SETTINGS_GROUP,
			AntispamSettings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => AntispamSettings::defaults(),
			)
		);
	}

	/**
	 * Convert the form input into normalised settings, delegating each
	 * provider's own slice to its sanitizer. Slices belonging to providers that
	 * aren't currently registered (e.g. a provider whose module is off or not
	 * installed) are preserved unchanged, so saving this tab never wipes keys
	 * entered earlier for another provider.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	public function sanitize( $input ) {
		// WordPress can run this twice on the option's first save, the second
		// time on its own output ({@see SanitizeOnce}).
		if ( SanitizeOnce::is_repeat( AntispamSettings::OPTION, $input ) ) {
			return $input;
		}

		return SanitizeOnce::remember( AntispamSettings::OPTION, $this->sanitize_input( $input ) );
	}

	/**
	 * Sanitize one form submission.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	private function sanitize_input( $input ) {
		// options.php passes null for every registered option in the shared
		// group that is absent from the POST body (General/Jobs tab saves
		// don't post this option) — preserve the stored settings instead of
		// letting an unrelated save reset the provider and its keys.
		if ( null === $input ) {
			return AntispamSettings::current();
		}

		$input     = is_array( $input ) ? $input : array();
		$providers = SpamProviderResolver::registered();
		$existing  = AntispamSettings::current();

		$provider_id = isset( $input['provider'] ) ? sanitize_key( $input['provider'] ) : 'none';
		if ( ! isset( $providers[ $provider_id ] ) ) {
			$provider_id = 'none';
		}

		$out              = $existing;
		$out['provider']  = $provider_id;
		$out['fail_open'] = ! empty( $input['fail_open'] );
		foreach ( $providers as $id => $provider ) {
			if ( isset( $input[ $id ] ) && is_array( $input[ $id ] ) ) {
				// string_map: the slice is stored and printed later, so each value
				// is cast inside the guard. An answer that broke, or that could
				// only be stored in part, keeps whatever was saved: half a slice
				// would drop a key in silence. An empty map is a provider
				// clearing its own keys, which is a normal answer.
				$clean = SpamProviderResolver::safe_call( $provider, 'sanitize_settings', array( (array) $input[ $id ] ), 'string_map' );
				if ( $clean['ok'] && $clean['value']['complete'] ) {
					$out[ $id ] = $clean['value']['map'];
				} else {
					$this->warn_provider_failed( $provider, $id );
				}
			}
		}

		return AntispamSettings::normalize( $out );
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

		echo '<p class="hp-set-intro">' . esc_html__( 'The form applicants fill in on your job pages: uploads, profile fields, and spam protection.', 'vakanssi' ) . '</p>';

		// One form for the whole tab: the Application form card posts
		// `vakanssi_settings` (scope: application) and the anti-spam cards
		// post `vakanssi_antispam` — both options are registered into the
		// shared group, so a single submit saves them together.
		$admin = vakanssi()->container()->get( 'admin' );
		$admin->settings_form_open( 'application' );
		$admin->render_application_form_card();
		$this->render_fields();
		$admin->settings_form_close();
	}

	/**
	 * Render just the anti-spam cards (no form or grid wrapper): a provider
	 * chooser, plus one card of key fields per registered provider that
	 * declares them.
	 *
	 * @return void
	 */
	public function render_fields() {
		$providers = SpamProviderResolver::registered();
		$current   = AntispamSettings::current();
		$selected  = isset( $current['provider'] ) ? (string) $current['provider'] : 'none';
		$option    = AntispamSettings::OPTION;

		SettingsUi::card_open( 'shield', __( 'Anti-spam challenge', 'vakanssi' ), __( 'Add a CAPTCHA on top of the built-in honeypot, time-trap, and rate limiting.', 'vakanssi' ), '', '', 'anti-spam', 'guide/receiving-applications#keeping-out-spam' );
		SettingsUi::row(
			__( 'Provider', 'vakanssi' ),
			static function () use ( $option, $providers, $selected ) {
				echo '<select id="vakanssi-antispam-provider" name="' . esc_attr( $option ) . '[provider]">';
				foreach ( $providers as $id => $provider ) {
					printf(
						'<option value="%s" %s>%s</option>',
						esc_attr( $id ),
						selected( $selected, $id, false ),
						esc_html( self::provider_label( $provider, $id ) )
					);
				}
				echo '</select>';

				// Selecting a provider and leaving its keys blank silently
				// enforces nothing: is_configured() is false, so the resolver
				// falls back to the baseline and no widget is even rendered.
				// Without this the operator believes a CAPTCHA is active when
				// none is — the worst kind of security setting.
				if ( isset( $providers[ $selected ] ) && 'none' !== $selected && ! self::provider_is_configured( $providers[ $selected ] ) ) {
					echo '<p class="notice notice-warning" style="padding:8px 12px;margin:8px 0 0">'
						. esc_html(
							sprintf(
								/* translators: %s: anti-spam provider name, e.g. "Cloudflare Turnstile". */
								__( '%s is selected but its keys are missing, so no challenge is being shown or enforced. Fill in both keys below to turn it on.', 'vakanssi' ),
								self::provider_label( $providers[ $selected ], $selected )
							)
						)
						. '</p>';
				}
			},
			'',
			'vakanssi-antispam-provider'
		);
		SettingsUi::row(
			__( 'Provider unreachable', 'vakanssi' ),
			static function () use ( $option, $current ) {
				$fail_open = ! isset( $current['fail_open'] ) || $current['fail_open'];
				echo '<label><input type="checkbox" name="' . esc_attr( $option ) . '[fail_open]" value="1"' . checked( $fail_open, true, false ) . ' /> ' . esc_html__( 'Let applications through if the challenge cannot be checked (fail open)', 'vakanssi' ) . '</label>';
				echo '<p class="description">' . esc_html__( 'Recommended. Unchecked, an outage or a provider that fails blocks real applicants too. The built-in defenses run either way.', 'vakanssi' ) . '</p>';
			}
		);
		SettingsUi::card_close();

		foreach ( $providers as $id => $provider ) {
			$described = SpamProviderResolver::safe_call( $provider, 'settings_fields', array(), 'array' );
			$fields    = $described['ok'] ? (array) $described['value'] : array();
			if ( empty( $fields['fields'] ) || ! is_array( $fields['fields'] ) ) {
				continue;
			}
			$values = AntispamSettings::for_provider( $id );
			$title  = isset( $fields['label'] ) && is_string( $fields['label'] ) ? $fields['label'] : self::provider_label( $provider, $id );

			// The `antispam-<id>` anchor gives each card a stable
			// `id="card-antispam-<id>"`, which is how the settings script finds
			// it to collapse the providers that are not selected. That collapse
			// only ever toggles visibility: AntispamSettings::normalize()
			// rebuilds its output from the POST, so a provider whose inputs
			// stopped being RENDERED would silently lose its saved keys on the
			// next save. With JS off every card stays open — the behaviour that
			// shipped before this.
			SettingsUi::card_open(
				'lock',
				$title,
				'',
				$id === $selected ? 'is-active-provider' : '',
				'',
				'antispam-' . $id,
				'admin/settings#application-form'
			);
			foreach ( $fields['fields'] as $key => $def ) {
				// A field definition is provider data too: only take strings, or
				// a hostile value throws when this prints it. isset() on an
				// object throws as well, so the definition itself is checked
				// before any of its keys are read.
				$def   = is_array( $def ) ? $def : array();
				$type  = isset( $def['type'] ) && is_string( $def['type'] ) ? $def['type'] : 'text';
				$label = isset( $def['label'] ) && is_string( $def['label'] ) ? $def['label'] : (string) $key;
				$value = isset( $values[ $key ] ) && is_scalar( $values[ $key ] ) ? (string) $values[ $key ] : '';
				SettingsUi::row(
					$label,
					static function () use ( $option, $id, $key, $type, $value ) {
						printf(
							'<input type="%s" id="vakanssi-antispam-%s-%s" class="regular-text" name="%s[%s][%s]" value="%s" autocomplete="off" />',
							esc_attr( $type ),
							esc_attr( $id ),
							esc_attr( $key ),
							esc_attr( $option ),
							esc_attr( $id ),
							esc_attr( $key ),
							esc_attr( $value )
						);
					},
					'',
					'vakanssi-antispam-' . $id . '-' . $key
				);
			}

			// Last, not first: the status is a verdict on the keys above it, and
			// the button that re-checks them belongs next to that verdict rather
			// than ahead of the fields it depends on.
			$this->render_status_row( $id, $provider, $selected );
			SettingsUi::card_close();
		}
	}

	/**
	 * A provider's own name, or its id when it cannot give one.
	 *
	 * @param mixed  $provider Provider.
	 * @param string $id       Provider id, used when there is no usable label.
	 * @return string
	 */
	private static function provider_label( $provider, $id ) {
		$label = SpamProviderResolver::safe_call( $provider, 'label', array(), 'string' );

		return $label['ok'] && '' !== $label['value'] ? (string) $label['value'] : (string) $id;
	}

	/**
	 * Whether a provider says it is configured. One that cannot answer is not.
	 *
	 * @param mixed $provider Provider.
	 * @return bool
	 */
	private static function provider_is_configured( $provider ) {
		$configured = SpamProviderResolver::safe_call( $provider, 'is_configured', array(), 'bool' );

		return $configured['ok'] && true === $configured['value'];
	}

	/**
	 * Tell the operator that a provider broke while its settings were saved.
	 *
	 * @param mixed  $provider Provider.
	 * @param string $id       Provider id.
	 * @return void
	 */
	private function warn_provider_failed( $provider, $id ) {
		if ( ! function_exists( 'add_settings_error' ) ) {
			return;
		}
		add_settings_error(
			AntispamSettings::OPTION,
			'vakanssi_antispam_provider_failed',
			sprintf(
				/* translators: %s: anti-spam provider name. */
				__( 'The %s keys were not saved: that provider did not return them in a form this plugin can store. Your previous keys are still in place, and the PHP error log has the cause.', 'vakanssi' ),
				esc_html( self::provider_label( $provider, $id ) )
			),
			'warning'
		);
	}

	/**
	 * The "is this actually protecting my form?" row at the top of a provider
	 * card: what state the provider is in, and a button to prove the keys work.
	 *
	 * The state is derived from what is already knowable — is it selected, are
	 * both keys present, and what did the last test say — so it is honest even
	 * before anyone presses Test.
	 *
	 * @param string       $id       Provider id.
	 * @param SpamProvider $provider The provider.
	 * @param string       $selected Currently selected provider id.
	 * @return void
	 */
	private function render_status_row( $id, $provider, $selected ) {
		$configured = self::provider_is_configured( $provider );
		$is_active  = ( $id === $selected );

		SettingsUi::row(
			__( 'Status', 'vakanssi' ),
			static function () use ( $id, $provider, $configured, $is_active ) {
				$state = AntispamSettings::status_line( $id, $configured, $is_active );

				printf(
					'<p class="vakanssi-antispam-state %s" data-vakanssi-antispam-state>%s</p>',
					esc_attr( $state['class'] ),
					esc_html( $state['text'] )
				);

				// Filled in by the script when a test returns. The result is
				// shown on the card it belongs to, next to the keys it is about,
				// rather than as a page-level notice.
				echo '<div class="notice inline vakanssi-antispam-result" hidden data-vakanssi-antispam-result></div>';

				// The tester needs a validated widget descriptor to load, the
				// saved site key for that widget, and a callable test_keys() for
				// the round trip. All three are optional methods a provider
				// written against SpamProvider may lack, so without them the
				// button is not shown. A test_keys() reached through __call()
				// can still turn out absent when clicked; the tester then
				// answers that the provider is not available.
				if ( ! $configured || ! SpamProviderResolver::can_call( $provider, 'test_keys' ) || ! array_key_exists( $id, SpamProviderResolver::widget_scripts() ) ) {
					return;
				}
				$site_key = SpamProviderResolver::call_optional( $provider, 'site_key' );
				if ( ! is_string( $site_key ) || '' === $site_key ) {
					return;
				}

				// Deliberately NOT a <form>. These cards render inside the
				// WordPress settings <form action="options.php">, and HTML does
				// not allow nested forms: the parser discards the inner tag and
				// hoists its inputs into the settings form. That shipped a
				// second `action` field alongside the Settings API's own
				// `action=update`, and PHP keeps the LAST duplicate — so
				// pressing "Save changes" on this tab silently saved nothing.
				//
				// settings-antispam.js builds a throwaway form on <body> at
				// click time instead, which cannot collide with anything. The
				// button stays disabled until that script enables it: without
				// JS there is no way to obtain a challenge token, so a submit
				// could only ever report a failure that is not real.
				printf(
					'<div class="vakanssi-antispam-test" data-provider="%s" data-sitekey="%s" data-nonce="%s" data-endpoint="%s">',
					esc_attr( $id ),
					esc_attr( $site_key ),
					esc_attr( wp_create_nonce( 'vakanssi_antispam_test' ) ),
					esc_url( admin_url( 'admin-ajax.php' ) )
				);
				printf(
					'<button type="button" class="button" disabled data-vakanssi-antispam-test>%s</button>',
					esc_html__( 'Test these keys', 'vakanssi' )
				);
				echo '<span class="vakanssi-antispam-widget" aria-live="polite"></span>';
				echo '<p class="description vakanssi-antispam-test-hint">'
					. esc_html__( 'Runs a real challenge with your saved keys. Save changes first.', 'vakanssi' )
					. '</p>';
				echo '</div>';
			}
		);
	}
}
