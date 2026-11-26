<?php
/**
 * First-run onboarding wizard (full-screen takeover).
 *
 * @package Vakanssi
 */

namespace Vakanssi\Admin;

use Vakanssi\Core\Branding;
use Vakanssi\Core\DesignTokens;
use Vakanssi\Core\Uninstall\Inventory;

use Vakanssi\Modules\Email\EmailTemplates;
use Vakanssi\Modules\Email\Mailer;
use Vakanssi\Support\EmailInput;
use Vakanssi\Modules\Jobs\JobPostType;
use Vakanssi\Modules\Jobs\LegacyBlockThemeArchive;
use Vakanssi\Modules\Jobs\PermalinkBase;
use Vakanssi\Modules\Jobs\PermalinkConflicts;
use Vakanssi\Modules\Jobs\SampleJobs;
use Vakanssi\Security\Capabilities;
use Vakanssi\Support\Svg;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A short, guided setup flow shown the first time an administrator activates
 * the plugin: company → emails → careers page → sample content → done. It
 * writes the same options/posts the individual screens do, so nothing here is
 * special-cased; the wizard is purely a friendlier on-ramp.
 *
 * Rendering is a full-screen takeover: the page is registered normally (so
 * capability mapping and re-runs keep working), but `load-{hook}` prints a
 * self-contained document and exits before any wp-admin chrome renders. Every
 * form posts to admin-post.php and works without JavaScript; setup.js only
 * adds inline validation and small conveniences.
 *
 * The mutating work lives in small, side-effect-only methods
 * ({@see save_company()}, {@see save_sender()}, {@see save_careers_page()},
 * {@see maybe_seed_sample()}, {@see complete()}) so it is unit-testable
 * without driving the HTTP/redirect layer.
 */
final class OnboardingWizard {

	/**
	 * Per-request memo of detected import sources (see import_sources()).
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private $import_sources = null;

	/**
	 * Per-request memo of "any job published?" (the addresses block asks once
	 * per page option).
	 *
	 * @var bool|null
	 */
	private $has_published_jobs = null;

	/**
	 * The class that says whether job pages can be branded (see __construct()).
	 *
	 * @var string
	 */
	private $legacy_archive = LegacyBlockThemeArchive::class;

	/**
	 * Admin page slug.
	 */
	const SLUG = 'vakanssi-setup';

	/**
	 * Option holding the auto-created careers page id.
	 */
	const CAREERS_OPTION = 'careers_page_id';

	/**
	 * Slugs that name a real WordPress path, so a page published there is
	 * permanently unreachable — the server resolves the directory (or core
	 * resolves the endpoint) before WordPress ever looks for a page.
	 *
	 * Distinct from slugs core already protects: it renames "Feed" to `feed-2`
	 * and "2026" to `2026-2` because those collide with REWRITE rules it owns.
	 * These collide with the filesystem and the REST route, which core does not
	 * guard.
	 *
	 * @var string[]
	 */
	const RESERVED_SLUGS = array( 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'wp-login', 'wp-cron' );

	/**
	 * Careers-step errors about the page picked under "Use an existing page".
	 * Their message renders inside that option, so the step reopens on it.
	 *
	 * @var string[]
	 */
	const EXISTING_PAGE_ERRORS = array( 'careers_page_invalid', 'careers_page_not_editable' );

	/**
	 * Per-user transient prefix holding the page a refused "Use an existing
	 * page" submit picked, so the step reopens with that page selected.
	 */
	const PICKED_TRANSIENT = 'vakanssi_wizard_picked_';

	/**
	 * Total number of steps. The import step (4) only appears when another
	 * hiring plugin's data is detected; canonical step numbers never shift,
	 * so deep links (e.g. the dashboard checklist's step=3) stay stable.
	 */
	const STEPS = 6;

	/**
	 * Every field a wizard step posts. {@see self::posted_fields()} reads these
	 * and nothing else.
	 */
	const POSTED_FIELDS = array(
		'company_name',
		'brand_color',
		'brand_color_custom',
		'careers_mode',
		'careers_action',
		'careers_page',
		'careers_title',
		'run_import',
		'from_name',
		'from_email',
		'notify_email',
		'send_test',
		'install_sample',
	);

	/**
	 * Transient holding the careers-page render verification, with the time
	 * it ran, so the done step shows the verdict the final POST stored instead
	 * of checking again. No expiry: cleared by the saves that can change what
	 * the careers page renders ({@see CareersPageReach::register_invalidation()}),
	 * by the wizard's careers-page save and by every import batch
	 * (ImportRunner). It expired after a minute until 1.3.6, so the receipt
	 * then said the page had never been checked.
	 */
	const VERIFY_TRANSIENT = 'vakanssi_careers_verify';

	/**
	 * Seconds a stored verdict is reused by {@see verify_careers_page()}
	 * without $force. An older one is still shown, with its time.
	 */
	const VERIFY_FRESH_FOR = MINUTE_IN_SECONDS;

	/**
	 * Nonce action carried by the redirect after an import batch on step 4.
	 * Only a request that carries it clicks the next batch by itself; see
	 * {@see render_step_import()}.
	 */
	const IMPORT_CONTINUE_NONCE = 'vakanssi_onboarding_import_continue';

	/**
	 * Nonce action on the done step's check link, the only GET that runs the
	 * careers-page check; see {@see render_step_done()}.
	 */
	const RECHECK_NONCE = 'vakanssi_onboarding_recheck';

	/**
	 * Admin-post action and nonce of the Finish screen's "Add to menu" button
	 * (see {@see handle_add_to_menu()}).
	 */
	const MENU_ACTION = 'vakanssi_careers_menu';

	/**
	 * Nonce action for the add-to-menu failure redirect back to Finish.
	 */
	const MENU_FAILED_NONCE = 'vakanssi_careers_menu_failed';

	/**
	 * Page slugs that usually mean "this is the site's careers page".
	 *
	 * @var string[]
	 */
	private const CANDIDATE_SLUGS = array(
		'careers',
		'career',
		'jobs',
		'job-openings',
		'vacancies',
		'vacancy',
		'positions',
		'open-positions',
		'openings',
		'join-us',
		'join-our-team',
		'work-with-us',
		'work-for-us',
		'hiring',
		'recruitment',
	);

	/**
	 * Constructor.
	 *
	 * The test suite runs on a WordPress that has register_block_template(),
	 * so it passes a LegacyBlockThemeArchive subclass that forces the
	 * WP < 6.7 block-theme answer, the same seam the notice's tests use.
	 *
	 * @param string $legacy_archive LegacyBlockThemeArchive or a subclass.
	 */
	public function __construct( $legacy_archive = LegacyBlockThemeArchive::class ) {
		if ( is_string( $legacy_archive ) && is_a( $legacy_archive, LegacyBlockThemeArchive::class, true ) ) {
			$this->legacy_archive = $legacy_archive;
		}
	}

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'register_page' ), 99 );
		add_action( 'admin_init', array( $this, 'maybe_redirect' ) );
		add_action( 'admin_post_vakanssi_onboarding', array( $this, 'handle' ) );
		add_action( 'admin_post_vakanssi_careers_menu', array( $this, 'handle_add_to_menu' ) ); // self::MENU_ACTION; a literal, as AdminNoticeInventoryTest reads hook names.
	}

	/**
	 * Register the wizard as a sub-page of the Hiring menu.
	 *
	 * While setup is incomplete it shows as a "Setup" item; once complete it is
	 * removed from the menu but stays reachable by URL (e.g. the Dashboard's
	 * "Run setup again" link).
	 *
	 * @return void
	 */
	public function register_page() {
		// While setup is incomplete, show "Setup" under the Hiring menu. Once
		// complete, register the page with NO menu parent: it stays reachable by
		// URL — the Dashboard's "Run the setup wizard" link and re-runs — but is
		// hidden from the menu. We must NOT call remove_submenu_page(), which ALSO
		// strips the page from the access map and makes a re-run 403.
		//
		// "No parent" is an empty string, NOT `null`. `add_submenu_page()` runs the
		// parent slug through `plugin_basename()` → `wp_normalize_path()`, which
		// only casts to string as of WordPress 7.0; before that (6.6, our minimum,
		// included) a `null` parent raises two PHP 8.1+ deprecations on every
		// wp-admin page load, site-wide.
		$parent = vakanssi_option( 'onboarded' ) ? '' : Admin::MENU_SLUG;

		$hook = add_submenu_page(
			$parent,
			__( 'Set up Vakanssi', 'vakanssi' ),
			__( 'Setup', 'vakanssi' ),
			Capabilities::MANAGE_SETTINGS,
			self::SLUG,
			array( $this, 'render' )
		);

		// The hook suffix differs between the two registrations above (menued vs
		// hidden), so it is captured — never hardcoded. `load-` fires before
		// admin-header.php, letting the takeover replace all wp-admin chrome.
		if ( is_string( $hook ) && '' !== $hook ) {
			add_action( 'load-' . $hook, array( $this, 'takeover' ) );
		}
	}

	/**
	 * Redirect to the wizard once, right after activation.
	 *
	 * @return void
	 */
	public function maybe_redirect() {
		$activator = (int) get_transient( 'vakanssi_activation_redirect' );
		if ( $activator <= 0 ) {
			return;
		}
		// The transient names the admin who activated; leave it in place for
		// them rather than hijacking whichever admin happens to load a page
		// first within the window.
		if ( get_current_user_id() !== $activator ) {
			return;
		}
		delete_transient( 'vakanssi_activation_redirect' );

		// Never hijack bulk plugin activation, AJAX, or network admin.
		if ( wp_doing_ajax() || is_network_admin() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check only, no data is read or acted upon.
		if ( isset( $_GET['activate-multi'] ) ) {
			return;
		}
		if ( vakanssi_option( 'onboarded' ) || ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Process a step submission, then redirect to the next step.
	 *
	 * Validation happens here, before anything is saved; a failure redirects
	 * back to the same step with an error CODE (never a value) in the URL.
	 *
	 * @return void
	 */
	public function handle() {
		check_admin_referer( 'vakanssi_onboarding' );

		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to set up Vakanssi.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		// Clamp BEFORE dispatch: a garbage step value must never reach the
		// default branch's side effects (sample seeding) by accident. (int),
		// not absint(): absint( -6 ) is 6, the sample step, which is exactly
		// the branch this clamp exists to keep garbage away from.
		$step = isset( $_POST['step'] ) ? max( 1, min( self::STEPS, (int) $_POST['step'] ) ) : 1;

		$input = self::posted_fields();

		switch ( $step ) {
			case 1:
				// Welcome collects nothing; the submit just advances.
				break;
			case 2:
				if ( ! isset( $input['company_name'] ) || '' === $input['company_name'] ) {
					$this->redirect_to_step( 2, array( 'error' => 'company_name' ) );
				}
				$this->save_company( $input );
				break;
			case 3:
				$result = $this->save_careers_page( $input );
				if ( is_wp_error( $result ) ) {
					// Unknown codes (a failed wp_insert_post, a security
					// plugin's veto) still deserve visible feedback: normalize
					// them to the generic careers_failed message.
					$code = $result->get_error_code();
					if ( '' === self::careers_error_message( $code ) ) {
						$code = 'careers_failed';
					}
					$args = array( 'error' => $code );
					if ( in_array( $code, self::EXISTING_PAGE_ERRORS, true ) && ! empty( $input['careers_page'] ) ) {
						set_transient( self::PICKED_TRANSIENT . get_current_user_id(), absint( $input['careers_page'] ), 10 * MINUTE_IN_SECONDS );
					} else {
						delete_transient( self::PICKED_TRANSIENT . get_current_user_id() );
					}
					if ( isset( $input['careers_title'] ) && '' !== $input['careers_title'] ) {
						// Carry the typed title through the redirect so a
						// validation bounce never eats the user's input.
						$args['careers_title'] = rawurlencode( $input['careers_title'] );
					}
					$this->redirect_to_step( 3, $args );
				}
				// A refusal's picked page is spent once the step succeeds.
				delete_transient( self::PICKED_TRANSIENT . get_current_user_id() );
				// The import step only exists when there is something to import.
				if ( ! $this->import_step_available() ) {
					$this->redirect_to_step( 5 );
				}
				break;
			case 4:
				if ( ! empty( $input['run_import'] ) && class_exists( \Vakanssi\Modules\Import\ImportRunner::class ) ) {
					$source = sanitize_key( $input['run_import'] );
					$batch  = ( new \Vakanssi\Modules\Import\ImportRunner() )->run_batch( $source );
					$args   = is_wp_error( $batch )
						? array( 'error' => $batch->get_error_code() )
						: array(
							'importing' => $source,
							'_wpnonce'  => wp_create_nonce( self::IMPORT_CONTINUE_NONCE ),
						);
					// Batches loop on this step until finished; the user
					// advances with the Continue button whenever they like.
					$this->redirect_to_step( 4, $args );
				}
				break;
			case 5:
				foreach ( array( 'from_email', 'notify_email' ) as $field ) {
					if ( empty( $input[ $field ] ) || ! is_email( $input[ $field ] ) ) {
						$this->redirect_to_step( 5, array( 'error' => $field ) );
					}
				}
				$this->save_sender( $input );
				if ( isset( $input['send_test'] ) ) {
					$sent = $this->send_test_email();
					$this->redirect_to_step( 5, array( 'test' => $sent ? 'sent' : 'failed' ) );
				}
				// Reaching the receipt means setup is complete; the sample
				// offer on the final screen is a bonus, not a gate.
				$this->complete();
				break;
			case 6:
			default:
				$this->maybe_seed_sample( $input );
				$this->redirect_to_step( 6 );
				break;
		}

		$this->redirect_to_step( min( $step + 1, self::STEPS ) );
	}

	/**
	 * The Finish screen's "Add to <menu> menu" button: append the careers page
	 * to the classic menu on the theme's header location, load the home page
	 * again to measure the result, then return to the Finish screen, which
	 * shows what was measured (not what was hoped for).
	 *
	 * Takes nothing from the request but the nonce: the page is the stored
	 * careers page and the menu is {@see CareersPageReach::header_menu()}.
	 * Idempotent, so a second POST adds nothing. Needs `edit_theme_options`,
	 * the capability core's own Menus screen needs, on top of the wizard's.
	 *
	 * Returns with a plain redirect rather than redirect_to_step(), which would
	 * also re-run the careers-page check for a menu edit.
	 *
	 * @return void
	 */
	public function handle_add_to_menu() {
		check_admin_referer( self::MENU_ACTION );

		if ( ! current_user_can( 'edit_theme_options' ) || ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to edit menus.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		$page_id = (int) vakanssi_option( self::CAREERS_OPTION, 0 );
		$result  = CareersPageReach::add_to_menu( $page_id );
		if ( ! is_wp_error( $result ) ) {
			CareersPageReach::measure( $page_id, true );
		}

		wp_safe_redirect(
			add_query_arg(
				is_wp_error( $result )
					? array(
						'menu'     => 'failed',
						'_wpnonce' => wp_create_nonce( self::MENU_FAILED_NONCE ),
					)
					: array(),
				$this->step_url( self::STEPS )
			)
		);
		exit;
	}

	/**
	 * The wizard's own fields, read one named key at a time.
	 *
	 * Each value is unslashed once, here, and passed through
	 * sanitize_text_field(). The step methods below receive plain strings and
	 * must not unslash again: a second wp_unslash() strips a real backslash out
	 * of a company name.
	 *
	 * The two email fields are also read through sanitize_email(). When the two
	 * sanitisers disagree, sanitising changed what was typed, so the field is
	 * left empty and the step reports the address as invalid rather than saving
	 * a different one.
	 *
	 * @return array<string, string>
	 */
	private static function posted_fields() {
		$input = array();
		foreach ( self::POSTED_FIELDS as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() runs check_admin_referer( 'vakanssi_onboarding' ) before calling this.
			if ( isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
				$input[ $key ] = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
			}
		}
		foreach ( array( 'from_email', 'notify_email' ) as $key ) {
			if ( ! isset( $input[ $key ] ) ) {
				continue;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above; isset() and is_scalar() checked in the loop above.
			$as_email      = isset( $_POST[ $key ] ) ? sanitize_email( wp_unslash( $_POST[ $key ] ) ) : '';
			$address       = EmailInput::agreed_or_blank( $input[ $key ], $as_email );
			$input[ $key ] = null === $address ? '' : $address;
		}
		return $input;
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Side-effect-only step logic (unit-testable)                           */
	/* --------------------------------------------------------------------- */

	/**
	 * Persist the company name into the shared settings option.
	 *
	 * Merges over the raw option through {@see Admin::update_settings_raw()} —
	 * not the Settings API — so sibling keys such as `permalink_base` survive
	 * AND are not re-validated by the registered sanitizer (which would run on
	 * this update_option() call too, since it admin-post's rather than going
	 * through options.php). Also clears the permalink auto-selection
	 * transient: the wizard's step-1 panel has now delivered that message.
	 *
	 * @param array<string, mixed> $input Unslashed, sanitize_text_field()'d field
	 *                                     values from {@see self::posted_fields()}
	 *                                     when called from handle(). Never pass
	 *                                     slashed $_POST here.
	 * @return string The sanitised company name.
	 */
	public function save_company( array $input ) {
		$name = isset( $input['company_name'] ) ? sanitize_text_field( (string) $input['company_name'] ) : '';

		Admin::update_settings_raw( array( 'company_name' => $name ) );

		$this->save_brand_color( $input );

		PermalinkConflicts::forget_autoselected();

		$this->resolve_base_conflict();

		return $name;
	}

	/**
	 * Store the brand colour the Company step collected, into the one stored
	 * value Settings → General edits (`vakanssi_email_settings['accent_color']`,
	 * read by Branding::accent()), so both are one source of truth for every
	 * candidate surface.
	 *
	 * A typed custom hex wins over a preset; anything that is not a colour
	 * leaves the stored value alone (never silently resets to the default).
	 *
	 * @param array<string, mixed> $input Unslashed, sanitize_text_field()'d field
	 *                                     values from {@see self::posted_fields()}
	 *                                     when called from handle(). Never pass
	 *                                     slashed $_POST here.
	 * @return string The stored hex, or '' when nothing valid was submitted.
	 */
	public function save_brand_color( array $input ) {
		$typed = isset( $input['brand_color_custom'] ) ? trim( sanitize_text_field( (string) $input['brand_color_custom'] ) ) : '';
		if ( preg_match( '/^[0-9a-fA-F]{3}$|^[0-9a-fA-F]{6}$/', $typed ) ) {
			$typed = '#' . $typed; // A bare hex is a hex.
		}
		$custom = '' !== $typed ? Branding::normalize_hex( $typed ) : null;
		$preset = isset( $input['brand_color'] ) ? Branding::normalize_hex( sanitize_text_field( (string) $input['brand_color'] ) ) : null;
		$hex    = null !== $custom ? $custom : $preset;
		if ( null === $hex ) {
			return '';
		}

		Admin::update_email_settings_raw( array( 'accent_color' => $hex ) );

		return $hex;
	}

	/**
	 * Move the job URL base off a slug something else already owns.
	 *
	 * The screen this runs from warns about the clash and offers a one-click
	 * switch, but nothing required the click — so setup could be completed with
	 * every single job URL 404ing. The realistic way in is a site whose owner
	 * renamed the category base to `jobs`: WordPress then answers `/jobs/news/`
	 * with the category and `/jobs/senior-designer/` with nothing at all.
	 *
	 * Continuing past the warning now moves the base itself, using the same
	 * first-free pick and the same "we changed this, here's why" transient that
	 * activation already uses, so the next screen explains it rather than
	 * surprising anyone. Leaving the user on a dead end to enforce a click
	 * would be worse than choosing a base that works.
	 *
	 * Does nothing when there is no conflict, or when no candidate base is free
	 * either — in which case the manual switch link stays on screen.
	 *
	 * @return void
	 */
	private function resolve_base_conflict() {
		if ( array() === PermalinkBase::conflicts() ) {
			return;
		}

		$free = PermalinkBase::first_free();
		if ( '' === $free || PermalinkBase::base() === $free || array() !== PermalinkBase::conflicts( $free ) ) {
			return;
		}

		$clashed = PermalinkBase::base();
		Admin::update_settings_raw( array( 'permalink_base' => $free ) );
		vakanssi_update_option( 'flush_rewrites', '1' );
		PermalinkConflicts::remember_autoselected( $free, $clashed, DAY_IN_SECONDS );
	}

	/**
	 * Persist sender identity into the shared email-settings option.
	 *
	 * Merges over existing values so per-template overrides are preserved.
	 *
	 * @param array<string, mixed> $input Unslashed, sanitize_text_field()'d field
	 *                                     values from {@see self::posted_fields()}
	 *                                     when called from handle(). Never pass
	 *                                     slashed $_POST here.
	 * @return void
	 */
	public function save_sender( array $input ) {
		$settings = (array) get_option( EmailTemplates::OPTION, array() );

		if ( isset( $input['from_name'] ) ) {
			$settings['from_name'] = sanitize_text_field( (string) $input['from_name'] );
		}
		// An address that sanitisation had to rewrite is not the one the admin
		// typed, so it is not stored at all — leaving the previous value (or
		// nothing) rather than silently pointing the site's mail somewhere else.
		// See {@see \Vakanssi\Support\EmailInput}.
		foreach ( array( 'from_email', 'notify_email' ) as $field ) {
			if ( ! isset( $input[ $field ] ) ) {
				continue;
			}
			$value = EmailInput::validated_or_blank( $input[ $field ] );
			if ( null !== $value ) {
				$settings[ $field ] = $value;
			}
		}

		Admin::update_email_settings_raw( $settings );
	}

	/**
	 * Store the careers page: create a fresh one, adopt an existing page, or skip.
	 *
	 * Create mode is idempotent (reuses the stored page while it is still
	 * published, recreates it when it was deleted). Existing mode appends the
	 * jobs shortcode only when the page does not already render jobs.
	 *
	 * @param array<string, mixed> $input Unslashed, sanitize_text_field()'d field
	 *                                     values from {@see self::posted_fields()}
	 *                                     when called from handle(). Never pass
	 *                                     slashed $_POST here.
	 * @return int|\WP_Error Careers page id (0 when skipped/invalid), or a WP_Error.
	 */
	public function save_careers_page( array $input ) {
		// Whatever happens below may change what the careers page renders,
		// and which page the home-page link check looks for.
		delete_transient( self::VERIFY_TRANSIENT );
		CareersPageReach::forget();

		$mode = isset( $input['careers_mode'] ) ? sanitize_key( $input['careers_mode'] ) : 'create';

		// Back-compat with the previous field name.
		if ( isset( $input['careers_action'] ) && ! isset( $input['careers_mode'] ) ) {
			$mode = sanitize_key( $input['careers_action'] );
		}

		if ( 'skip' === $mode ) {
			return 0;
		}

		if ( 'existing' === $mode ) {
			$page_id = isset( $input['careers_page'] ) ? absint( $input['careers_page'] ) : 0;
			$page    = $page_id ? get_post( $page_id ) : null;
			if ( ! $page instanceof \WP_Post || 'page' !== $page->post_type || 'publish' !== $page->post_status ) {
				// The user explicitly picked a page — a silent skip would
				// leave them believing it was connected.
				return new \WP_Error( 'careers_page_invalid', self::careers_error_message( 'careers_page_invalid' ) );
			}

			// Add the embed only when the page does not already show jobs
			// (shortcode, Vakanssi block, or an embed inside builder data) —
			// adopting a page that never renders jobs is the worse failure.
			// Builder-owned pages render from their own meta, not post_content,
			// so appending an embed there does nothing: never auto-edit
			// them. {@see careers_embed_pending()} derives the manual step
			// that the next wizard screens surface instead.
			// A page that already lists another plugin's jobs is left alone
			// too: appending here would put two boards and two apply paths on
			// the site's live careers URL. {@see careers_rival_listing()}
			// surfaces the import-then-replace step instead.
			if ( ! self::page_renders_jobs( $page )
				&& '' === self::detect_page_builder( $page )
				&& '' === self::rival_listing( $page ) ) {
				// Match the page's own format: a real block on block content
				// (visible and movable in the editor UI), the shortcode on
				// classic content.
				$embed = has_blocks( $page->post_content ) ? '<!-- wp:vakanssi/jobs /-->' : '[vakanssi_jobs]';

				// The wizard needs only the plugin's settings capability, which
				// the HR / Compliance role holds without being able to edit
				// pages: never rewrite a page the current user could not edit
				// themselves.
				if ( ! current_user_can( 'edit_post', $page_id ) ) {
					return new \WP_Error( 'careers_page_not_editable', self::careers_error_message( 'careers_page_not_editable' ) );
				}

				$content = $page->post_content . "\n\n" . $embed;

				// For a user without unfiltered_html (a site admin on multisite,
				// or any admin under DISALLOW_UNFILTERED_HTML) wp_update_post()
				// runs kses over the whole page, title included, which deletes
				// embeds, scripts and event attributes the owner put there. The
				// only thing this save adds is the fixed embed above; everything
				// else is the page exactly as stored. So, for this one row only,
				// the page's own fields are put back as stored (plus the embed)
				// on wp_insert_post_data, the last filter before the row is
				// written, whose $data is slashed. Kses stays on for everything
				// else, including any post or comment another plugin's save
				// hook writes during this save.
				$keep = null;
				if ( ! current_user_can( 'unfiltered_html' ) ) {
					$stored = wp_slash(
						array(
							'post_content'          => $content,
							'post_title'            => $page->post_title,
							'post_excerpt'          => $page->post_excerpt,
							'post_content_filtered' => $page->post_content_filtered,
						)
					);
					$keep   = static function ( $data, $postarr ) use ( $page_id, $stored, &$keep ) {
						if ( ! isset( $postarr['ID'] ) || (int) $postarr['ID'] !== $page_id ) {
							return $data;
						}
						remove_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX );
						return array_merge( $data, $stored );
					};
					add_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX, 2 );
				}
				try {
					// wp_update_post() unslashes, and this content came straight
					// from the database: slash it, or every backslash on the
					// owner's page goes, including the \u0022-style escapes the
					// block editor stores in block attributes.
					wp_update_post(
						wp_slash(
							array(
								'ID'           => $page_id,
								'post_content' => $content,
							)
						)
					);
				} finally {
					if ( null !== $keep ) {
						remove_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX );
					}
				}
			}

			vakanssi_update_option( self::CAREERS_OPTION, $page_id );
			$this->enable_page_mode( $page_id );

			return $page_id;
		}

		if ( 'restore' === $mode ) {
			$trashed = (int) vakanssi_option( self::CAREERS_OPTION, 0 );
			if ( $trashed <= 0 || 'trash' !== get_post_status( $trashed ) ) {
				return 0;
			}
			// Pages > Trash asks delete_post to restore a page; this also
			// publishes and edits it, so publish_pages and edit_post too.
			if ( ! current_user_can( 'publish_pages' ) ) {
				return new \WP_Error( 'careers_cannot_publish', self::careers_error_message( 'careers_cannot_publish' ) );
			}
			if ( ! current_user_can( 'edit_post', $trashed ) || ! current_user_can( 'delete_post', $trashed ) ) {
				return new \WP_Error( 'careers_cannot_restore', self::careers_error_message( 'careers_cannot_restore' ) );
			}

			wp_untrash_post( $trashed );
			// Untrash restores the pre-trash status, which may be draft —
			// the user asked for their careers page back, so publish it.
			wp_publish_post( $trashed );
			vakanssi_update_option( self::CAREERS_OPTION, $trashed );
			$this->enable_page_mode( $trashed );

			return $trashed;
		}

		$existing = (int) vakanssi_option( self::CAREERS_OPTION, 0 );
		if ( $existing > 0 && 'publish' === get_post_status( $existing ) ) {
			$this->enable_page_mode( $existing );
			return $existing;
		}

		// Creating a page publishes it; the settings capability alone is not enough.
		if ( ! current_user_can( 'edit_pages' ) || ! current_user_can( 'publish_pages' ) ) {
			return new \WP_Error( 'careers_cannot_publish', self::careers_error_message( 'careers_cannot_publish' ) );
		}

		$title = isset( $input['careers_title'] ) ? sanitize_text_field( (string) $input['careers_title'] ) : '';
		$title = '' !== $title ? $title : __( 'Careers', 'vakanssi' );
		$slug  = sanitize_title( $title );

		// Refuse to create a near-duplicate next to a page the user already
		// has: wp_unique_post_slug() dedupes hierarchical slugs against ANY
		// status (drafts included), so WordPress would quietly publish this at
		// careers-2 while the original page (in menus, indexed) never shows a
		// job. Trashed pages don't collide — core renames their slug on trash.
		$clash = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'any',
				'name'           => $slug,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		if ( array() !== $clash ) {
			return new \WP_Error( 'careers_slug_exists', self::careers_error_message( 'careers_slug_exists' ) );
		}

		// WordPress suffixes a slug that collides with a rewrite rule ("Feed"
		// becomes feed-2), but it cannot rescue one that collides with a real
		// DIRECTORY: a page named "wp-admin" is published at /wp-admin/, which
		// the web server hands to WordPress core long before the page is ever
		// looked up. The page exists and can never be opened. Refuse the title
		// instead of publishing something unreachable.
		if ( in_array( $slug, self::RESERVED_SLUGS, true ) ) {
			return new \WP_Error( 'careers_slug_reserved', self::careers_error_message( 'careers_slug_reserved' ) );
		}

		// wp_insert_post() unslashes; the title was already unslashed once.
		$page_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => $title,
					// A real block where the block editor manages pages (the user
					// sees and can move it); the shortcode under classic editing.
					'post_content' => use_block_editor_for_post_type( 'page' ) ? '<!-- wp:vakanssi/jobs /-->' : '[vakanssi_jobs]',
				)
			),
			true
		);

		if ( is_wp_error( $page_id ) ) {
			return $page_id;
		}

		// Marks the page as the plugin's own, so an uninstall with the purge
		// opt-in can move it to the Trash (and never a page the owner picked).
		// The value is the page's own ID: duplicating tools copy every meta key,
		// and a copied mark then names a different page, so the copy is kept.
		update_post_meta( (int) $page_id, Inventory::CREATED_PAGE_META, (string) (int) $page_id );

		vakanssi_update_option( self::CAREERS_OPTION, (int) $page_id );
		$this->enable_page_mode( (int) $page_id );

		return (int) $page_id;
	}

	/**
	 * Switch to "page mode": the chosen page is the one jobs index, so the
	 * built-in archive turns off (single jobs keep the base as their URL
	 * prefix). This is also what lets a page legally own the base slug — with
	 * the archive disabled, PermalinkBase treats that as the intended setup,
	 * which dissolves the activation-time collision default (base `careers` +
	 * default page title "Careers"). Re-enable the archive any time under
	 * Settings → Jobs & Careers.
	 *
	 * @return void
	 */
	private function enable_page_mode( $page_id = 0 ) {
		if ( ! empty( vakanssi_setting( 'disable_archive', false ) ) ) {
			return;
		}

		// Admin::update_settings_raw() merges over the raw vakanssi_settings
		// option and temporarily detaches the registered sanitizer, exactly
		// like save_company() above — so sibling keys survive and are not
		// re-validated. Bypassing the sanitizer means the flush it would
		// otherwise flag (Admin::sanitize_settings()) never fires, hence the
		// explicit flag below.
		$settings = array( 'disable_archive' => true );

		$adopt = $this->base_to_adopt( (int) $page_id );
		if ( '' !== $adopt ) {
			$settings['permalink_base'] = $adopt;
		}

		Admin::update_settings_raw( $settings );
		vakanssi_update_option( 'flush_rewrites', '1' );
	}

	/**
	 * The job URL base page mode should switch to, or '' to leave it alone.
	 *
	 * Page mode makes the careers page the one jobs index, but it used to leave
	 * the SINGLE-job base pointing somewhere else, so a first-run site ended up
	 * serving its listing and its jobs from two unrelated URL trees:
	 *
	 *   - default run: page `/careers/`, jobs `/jobs/{slug}/`, and `/jobs/`
	 *     itself a 404 — the address the wizard had just advertised;
	 *   - connecting a `/jobs` page the site already had: listing `/jobs/`,
	 *     jobs `/careers/{slug}/`, because activation had auto-selected
	 *     `careers` to dodge a base the archive could not share.
	 *
	 * Adopting the page's own slug collapses both to one namespace. The
	 * auto-selection that produced the second case is specifically obsolete
	 * here: it existed to keep the ARCHIVE off a slug a page owned, and page
	 * mode has just turned the archive off — {@see PermalinkBase::conflicts()}
	 * says as much.
	 *
	 * Deliberately conservative. It declines when:
	 *   - the page has no usable slug, or already matches the base;
	 *   - anything else claims that base (another CPT, a taxonomy — the
	 *     `category_base` case is a real one);
	 *   - published jobs already exist AND the current base was a deliberate
	 *     choice rather than activation's auto-pick. Re-pointing live job URLs
	 *     is the site owner's call, from Settings, not a side effect of a
	 *     wizard step.
	 *
	 * @param int $page_id Careers page id.
	 * @return string Base to adopt, or ''.
	 */
	private function base_to_adopt( $page_id ) {
		$page = $page_id ? get_post( $page_id ) : null;
		if ( ! $page instanceof \WP_Post ) {
			return '';
		}

		return $this->adoptable_base( sanitize_title( (string) $page->post_name ) );
	}

	/**
	 * Whether page mode may adopt a given page slug as the job URL base.
	 *
	 * The single set of rules behind {@see base_to_adopt()} (what save does)
	 * and {@see resulting_addresses()} (what the Careers step promises), so
	 * the two can never disagree.
	 *
	 * @param string $slug Sanitised page slug.
	 * @return string The slug when adoptable, '' to leave the base alone.
	 */
	private function adoptable_base( $slug ) {
		// enable_page_mode() returns before adopting anything once the archive
		// is already off (a page was connected before, or Settings turned it
		// off), so the base cannot move: say so, rather than promise it.
		if ( ! empty( vakanssi_setting( 'disable_archive', false ) ) ) {
			return '';
		}
		if ( '' === $slug || PermalinkBase::base() === $slug ) {
			return '';
		}

		// Plain ASCII only. A non-Latin title (a Hebrew "דרושים" careers page,
		// say) sanitises to a PERCENT-ENCODED slug, which WordPress serves
		// happily as a page but which does not match as a rewrite base: adopting
		// it published a working listing whose every job link 404'd. A page can
		// keep its own encoded address; the job base stays where it was, and the
		// listing simply lives at a different path than the jobs. That is the
		// pre-existing split, and it beats breaking the job URLs.
		if ( ! preg_match( '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', $slug ) ) {
			return '';
		}

		// Page conflicts are skipped on purpose (and not even looked up).
		// `conflicts()` reports a page sitting on the base only while the
		// archive is ENABLED, and this runs a moment before it is disabled — in
		// the state this base will actually live in, a page owning the slug is
		// the intended setup, not a clash (that is the whole premise of page
		// mode). Post types and taxonomies still compete for the single-job
		// rule and remain disqualifying.
		if ( array() !== PermalinkBase::conflicts( $slug, false ) ) {
			return '';
		}

		if ( $this->has_published_jobs() && '' === (string) get_transient( PermalinkConflicts::AUTOSELECTED ) ) {
			return '';
		}

		return $slug;
	}

	/**
	 * Whether any job is already published under the current base.
	 *
	 * @return bool
	 */
	private function has_published_jobs() {
		if ( null !== $this->has_published_jobs ) {
			return $this->has_published_jobs;
		}
		$ids = get_posts(
			array(
				'post_type'      => JobPostType::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);

		$this->has_published_jobs = array() !== $ids;

		return $this->has_published_jobs;
	}

	/**
	 * The addresses a Careers-step choice will produce, computed with the same
	 * rules {@see save_careers_page()} applies, so the step can show them
	 * BEFORE the click instead of advertising a URL the click then changes.
	 *
	 * @param string $mode    careers_mode: create | existing | restore | skip.
	 * @param int    $page_id Page for existing/restore modes.
	 * @param string $title   Typed title for create mode ('' = the default).
	 * @return array{page: string, job: string, base: string, adopts: bool}
	 *               page: where the listing will be ('' when nothing lists jobs);
	 *               job: an example single-job URL with a `job-title` placeholder;
	 *               base: the job URL base after the choice; adopts: whether the
	 *               choice moves the base.
	 */
	public function resulting_addresses( $mode, $page_id = 0, $title = '' ) {
		$mode    = sanitize_key( (string) $mode );
		$current = PermalinkBase::base();
		$plain   = $this->plain_permalinks();
		$page    = '';
		$slug    = '';

		if ( 'existing' === $mode || 'restore' === $mode ) {
			$post = $page_id ? get_post( (int) $page_id ) : null;
			if ( $post instanceof \WP_Post ) {
				if ( 'trash' === $post->post_status ) {
					// Untrash restores the pre-trash slug (kept in meta by core).
					$desired = (string) get_post_meta( $post->ID, '_wp_desired_post_slug', true );
					$slug    = '' !== $desired ? $desired : preg_replace( '/__trashed(-\d+)?$/', '', (string) $post->post_name );
					$page    = $plain ? add_query_arg( 'page_id', $post->ID, home_url( '/' ) ) : home_url( '/' . $slug . '/' );
				} else {
					$slug = (string) $post->post_name;
					$page = (string) get_permalink( $post );
				}
				$slug = sanitize_title( $slug );
			}
		} elseif ( 'create' === $mode ) {
			$stored = (int) vakanssi_option( self::CAREERS_OPTION, 0 );
			if ( $stored > 0 && 'publish' === get_post_status( $stored ) ) {
				// Create mode is idempotent: with a published page already
				// stored, save reuses it whatever title was typed.
				$slug = sanitize_title( (string) get_post_field( 'post_name', $stored ) );
				$page = (string) get_permalink( $stored );
			} else {
				$title = sanitize_text_field( (string) $title );
				$slug  = sanitize_title( '' !== $title ? $title : __( 'Careers', 'vakanssi' ) );
				$page  = $plain ? add_query_arg( 'pagename', $slug, home_url( '/' ) ) : home_url( '/' . $slug . '/' );
			}
		} else {
			// Skip: nothing changes, so the truth is whatever lists jobs now.
			$page = $this->jobs_listing_url();
		}

		$adopted = '' !== $slug ? $this->adoptable_base( $slug ) : '';
		$base    = '' !== $adopted ? $adopted : $current;
		$job     = $plain
			? add_query_arg( JobPostType::POST_TYPE, 'job-title', home_url( '/' ) )
			: home_url( '/' . $base . '/job-title/' );

		return array(
			'page'   => $page,
			'job'    => $job,
			'base'   => $base,
			'adopts' => '' !== $adopted,
		);
	}

	/**
	 * The user-facing message for a careers-page error code.
	 *
	 * Single source for these strings: save_careers_page() puts them in its
	 * WP_Error and render_step_careers() shows them inline after the redirect
	 * (which only carries the code).
	 *
	 * @param string $code Error code.
	 * @return string
	 */
	private static function careers_error_message( $code ) {
		switch ( $code ) {
			case 'careers_slug_exists':
				return __( 'You already have a page at this address (it may be a draft). Connect it with “Use an existing page”, or rename this one.', 'vakanssi' );
			case 'careers_page_invalid':
				return __( 'That page can’t be used; it may have been unpublished or deleted since this list loaded. Pick another page.', 'vakanssi' );
			case 'careers_failed':
				return __( 'Your site refused to save the page. Try again, or connect an existing page instead.', 'vakanssi' );
			case 'careers_slug_reserved':
				return __( 'That name would put your careers page at an address WordPress itself uses, so nobody could open it. Pick a different name.', 'vakanssi' );
			case 'careers_page_not_editable':
				return __( 'Your account can’t edit that page, so the jobs list can’t be added to it. Pick a page you can edit, or ask an administrator.', 'vakanssi' );
			case 'careers_cannot_publish':
				return __( 'Your account can’t publish pages. Ask an administrator to create the careers page, or connect a page that already shows your jobs.', 'vakanssi' );
			case 'careers_cannot_restore':
				return __( 'Your account can’t restore that page. Ask an administrator to restore it, or create a new careers page instead.', 'vakanssi' );
		}

		return '';
	}

	/**
	 * Whether a page already renders the jobs list.
	 *
	 * Checks post_content for the shortcode or a Vakanssi block, and Elementor
	 * data (which renders from meta, not post_content) for an embedded
	 * shortcode widget.
	 *
	 * @param \WP_Post $page Page to inspect.
	 * @return bool
	 */
	private static function page_renders_jobs( \WP_Post $page ) {
		// Prefix match so `[vakanssi_jobs department="…"]` counts too.
		if ( false !== strpos( $page->post_content, '[vakanssi_jobs' ) || false !== strpos( $page->post_content, '[vakanssi_divi_jobs' ) || false !== strpos( $page->post_content, 'wp:vakanssi' ) ) {
			return true;
		}

		$elementor = get_post_meta( $page->ID, '_elementor_data', true );

		// Match the shortcode text, the legacy underscore token, and the native
		// widget's hyphenated widgetType.
		return is_string( $elementor )
			&& ( false !== strpos( $elementor, 'vakanssi_jobs' ) || false !== strpos( $elementor, 'vakanssi-jobs' ) );
	}

	/**
	 * Detect which page builder owns a page's rendering, if any.
	 *
	 * Builder pages render from their own meta and ignore post_content, so
	 * appending a shortcode to them silently does nothing — callers must not
	 * auto-edit these pages.
	 *
	 * @param \WP_Post $page Page to inspect.
	 * @return string Builder name, or '' for editor-owned content.
	 */
	private static function detect_page_builder( \WP_Post $page ) {
		foreach ( self::builder_signatures() as $sig ) {
			// Gated on the builder actually being ACTIVE: builder meta and
			// leftover markup survive deactivation, and once the builder is
			// gone the page renders plain post_content again — where an
			// appended shortcode works fine. Detecting on meta alone would
			// refuse to embed and leave a careers page with no jobs on it.
			if ( ! self::builder_is_active( $sig ) ) {
				continue;
			}

			if ( ! empty( $sig['content'] ) ) {
				if ( false !== strpos( $page->post_content, $sig['content'] ) ) {
					return $sig['name'];
				}
				continue;
			}

			$meta = get_post_meta( $page->ID, $sig['meta'], true );
			$hit  = isset( $sig['value'] ) ? $sig['value'] === $meta : '' !== (string) $meta;
			if ( $hit ) {
				return $sig['name'];
			}
		}

		return '';
	}

	/**
	 * Whether the builder behind a signature is installed and running.
	 *
	 * ANY of the declared signals is enough, because "is this builder active"
	 * has no single reliable spelling across products: a plugin may expose a
	 * version constant, a class, or a function, and a builder shipped as a
	 * THEME (Bricks) is best identified by the active template.
	 *
	 * Several signals per builder is deliberate rather than defensive
	 * clutter. Bricks and Oxygen are commercial, so their internals cannot be
	 * verified here by installing them, and a single guessed constant name
	 * that turns out to be wrong fails SILENTLY: detection never fires, the
	 * shortcode is appended to a page that renders from builder storage, and
	 * the user sees a careers page with no jobs on it — exactly the bug this
	 * guard exists to prevent. Their post meta keys are documented and
	 * dependable; the activation signals are the uncertain half, so each
	 * names more than one.
	 *
	 * @param array<string, string> $sig Builder signature.
	 * @return bool
	 */
	private static function builder_is_active( array $sig ) {
		if ( ! empty( $sig['const'] ) && defined( $sig['const'] ) ) {
			return true;
		}
		if ( ! empty( $sig['class'] ) && class_exists( $sig['class'] ) ) {
			return true;
		}
		if ( ! empty( $sig['function'] ) && function_exists( $sig['function'] ) ) {
			return true;
		}
		// get_template() is the PARENT theme, so a Bricks child theme counts.
		if ( ! empty( $sig['theme'] ) && get_template() === $sig['theme'] ) {
			return true;
		}

		return false;
	}

	/**
	 * How each supported page builder is recognised.
	 *
	 * `const`/`class`/`function`/`theme` prove the builder is running (any one
	 * of them, see {@see builder_is_active()}); `meta` (optionally with an
	 * exact `value`) or `content` proves it owns THIS page. Kept as data so
	 * the set is greppable and testable without defining a builder's constant
	 * inside the test process, which cannot be undone once done.
	 *
	 * Bricks and Oxygen render from their own storage exactly like Elementor
	 * and Divi, so appending a shortcode to `post_content` is a silent no-op
	 * on the front end — the failure the Elementor guard already existed to
	 * prevent, for two builders that were simply missing from the list.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function builder_signatures() {
		return array(
			array(
				'name'  => 'Elementor',
				'const' => 'ELEMENTOR_VERSION',
				'meta'  => '_elementor_edit_mode',
			),
			array(
				'name'  => 'Divi',
				'const' => 'ET_BUILDER_VERSION',
				'meta'  => '_et_pb_use_builder',
				'value' => 'on',
			),
			array(
				'name'  => 'Beaver Builder',
				'class' => '\FLBuilderModel',
				'meta'  => '_fl_builder_enabled',
			),
			array(
				'name'    => 'WPBakery',
				'const'   => 'WPB_VC_VERSION',
				'content' => '[vc_row',
			),
			array(
				// Bricks ships as a theme, so the active template is the
				// dependable signal; the constant is a bonus if it exists.
				'name'  => 'Bricks',
				'theme' => 'bricks',
				'const' => 'BRICKS_VERSION',
				'meta'  => '_bricks_editor_mode',
			),
			array(
				// `oxy_get_post_meta()` is Oxygen's own accessor for the meta
				// below, and third-party code is documented as feature-testing
				// for it — a steadier signal than a version constant.
				'name'     => 'Oxygen',
				'function' => 'oxy_get_post_meta',
				'const'    => 'CT_VERSION',
				'meta'     => 'ct_builder_shortcodes',
			),
		);
	}

	/**
	 * Published pages that look like an existing careers page.
	 *
	 * Ranked by adding up the evidence: a page that already renders a jobs
	 * list (ours, then a competitor's) scores highest, plus a careers-like
	 * slug, or failing that a careers-like title. Top three returned so the
	 * wizard can recommend connecting instead of creating a duplicate.
	 *
	 * @return \WP_Post[]
	 */
	public static function find_candidate_pages( $pages = null ) {
		if ( null === $pages ) {
			$pages = get_pages(
				array(
					'post_status' => 'publish',
					'number'      => 500,
				)
			);
		}
		$scored = array();

		foreach ( (array) $pages as $page ) {
			// Signals ADD UP. They used to be exclusive, with a careers-ish
			// slug winning outright, so a site whose real careers page was
			// `/work-with-us/` carrying `[jobs]` got three empty slug-matched
			// pages suggested and never the one actually showing jobs.
			$score = 0;

			// Already showing a jobs list is the strongest evidence a page IS
			// the careers page — ours outranks a competitor's only because
			// adopting it needs no further work from the user.
			// 6 so our own embed outranks every other combination (a rival
			// list on a careers-slugged page is the highest at 3 + 2): a page
			// already carrying our list was set up as the careers page by
			// someone, and connecting a different one would undo that.
			if ( self::page_renders_jobs( $page ) ) {
				$score += 6;
			} elseif ( '' !== self::rival_listing( $page ) ) {
				$score += 3;
			}

			if ( in_array( $page->post_name, self::CANDIDATE_SLUGS, true ) ) {
				$score += 2;
			} elseif ( in_array( sanitize_title( $page->post_title ), self::CANDIDATE_SLUGS, true ) ) {
				// Slug or title, not both: they are the same signal spelled
				// two ways, and a page usually derives one from the other.
				++$score;
			}

			if ( $score > 0 ) {
				$scored[] = array( $score, $page );
			}
		}

		usort(
			$scored,
			static function ( $a, $b ) {
				return $b[0] <=> $a[0];
			}
		);

		$candidates = array_slice( wp_list_pluck( $scored, 1 ), 0, 3 );

		/**
		 * Filters the pages the wizard suggests connecting as the careers page.
		 *
		 * @param \WP_Post[] $candidates Ranked candidate pages (max three).
		 */
		return array_values( (array) apply_filters( 'vakanssi/onboarding/candidate_pages', $candidates ) );
	}

	/**
	 * The builder name when the careers page still needs its jobs embed added
	 * by hand, or '' once it renders jobs.
	 *
	 * Derived from live page state on every call (nothing is persisted), so it
	 * can never go stale — it tracks the page even when the assignment changes
	 * through the Settings screen rather than the wizard.
	 *
	 * @return string
	 */
	public function careers_embed_pending() {
		$page_id = (int) vakanssi_option( self::CAREERS_OPTION, 0 );
		$page    = $page_id ? get_post( $page_id ) : null;

		if ( ! $page instanceof \WP_Post || 'publish' !== $page->post_status || self::page_renders_jobs( $page ) ) {
			return '';
		}

		return self::detect_page_builder( $page );
	}

	/**
	 * The other hiring plugin whose job list the connected careers page still
	 * shows, or '' when there is none.
	 *
	 * A sibling of {@see careers_embed_pending()} rather than a change to it:
	 * that method's string return is public API, and the two states need
	 * different advice. A builder page needs the embed pasted in by hand; a
	 * rival-listing page needs the old list IMPORTED and then REPLACED, and
	 * telling that user to paste our shortcode would hand them the dual
	 * listing this guard exists to prevent.
	 *
	 * @return string Translated plugin label, or ''.
	 */
	public function careers_rival_listing() {
		$page_id = (int) vakanssi_option( self::CAREERS_OPTION, 0 );
		$page    = $page_id ? get_post( $page_id ) : null;

		if ( ! $page instanceof \WP_Post || 'publish' !== $page->post_status || self::page_renders_jobs( $page ) ) {
			return '';
		}

		return self::rival_listing( $page );
	}

	/**
	 * Which other hiring plugin's listing this page renders, if any.
	 *
	 * Delegates to {@see \Vakanssi\Modules\Import\SourceRegistry}, so the
	 * markers live with the source that owns them and one definition serves
	 * both this and the candidate ranking. Guarded because the Import module
	 * can be absent.
	 *
	 * @param \WP_Post $page Page to inspect.
	 * @return string Translated plugin label, or ''.
	 */
	private static function rival_listing( \WP_Post $page ) {
		if ( ! class_exists( \Vakanssi\Modules\Import\SourceRegistry::class ) ) {
			return '';
		}

		return \Vakanssi\Modules\Import\SourceRegistry::listing_source_label( $page->post_content );
	}

	/**
	 * Detected import sources (empty when the module is absent or no other
	 * hiring plugin's data exists). Memoized per request — detection scans
	 * wp_posts and several render paths ask.
	 *
	 * @return array<int, array{key: string, label: string, jobs: int, applications: int}>
	 */
	private function import_sources() {
		if ( null === $this->import_sources ) {
			$this->import_sources = class_exists( \Vakanssi\Modules\Import\SourceRegistry::class )
				? \Vakanssi\Modules\Import\SourceRegistry::detect_all()
				: array();
		}

		return $this->import_sources;
	}

	/**
	 * Whether the wizard's import step has anything to offer.
	 *
	 * @return bool
	 */
	public function import_step_available() {
		return array() !== $this->import_sources();
	}

	/**
	 * Send a test email to confirm the site can actually deliver mail, using the
	 * configured sender identity. Shared by the setup wizard and the Tools ▸
	 * Status "Email test" card.
	 *
	 * Deliberately NOT gated on the Email module the way every automatic send is
	 * ({@see Mailer::sending_enabled()}). This is the one send the user asks for
	 * by clicking, to their own address, to find out whether the host can
	 * deliver mail at all; refusing it would turn a diagnostic into a dead
	 * button exactly when someone is diagnosing. Nothing candidate-facing goes
	 * out on this path.
	 *
	 * @param string $to Recipient. Defaults to the recruiter notification address.
	 * @return bool Whether wp_mail() accepted the message.
	 */
	public function send_test_email( $to = '' ) {
		$settings = (array) get_option( EmailTemplates::OPTION, array() );
		if ( '' === $to ) {
			$to = isset( $settings['notify_email'] ) ? (string) $settings['notify_email'] : '';
		}

		if ( ! is_email( $to ) ) {
			return false;
		}

		// Goes out through the same transport as real candidate mail, so a passing
		// test proves what production mail will do: HTML content type, configured
		// From + Reply-To, the branded wrapper, and the plain-text alternative
		// that decides how the message is scored on the way in. It used to call
		// wp_mail() itself, which meant this diagnostic sent a message shaped
		// differently from the ones it was diagnosing.
		//
		// Not through send_message(), which would gate it on the module, log it
		// against no application, and expose an operator's own diagnostic to the
		// send_args reroute filter that the messages it is testing legitimately
		// answer to.
		$intro  = __( 'This is a test email from Vakanssi.', 'vakanssi' );
		$detail = __( "If you're reading it, application notifications will reach this inbox. If it landed in spam, your host's mail configuration (SPF/DKIM for the from-address domain) is worth a look.", 'vakanssi' );
		$body   = ( new EmailTemplates() )->shell( '<p>' . esc_html( $intro ) . '</p><p>' . esc_html( $detail ) . '</p>' );

		return Mailer::dispatch( $to, __( 'Vakanssi test email', 'vakanssi' ), $body );
	}

	/**
	 * Fetch the careers page and check the jobs list actually renders.
	 *
	 * This is the difference between "we edited a database row" and "your
	 * page works": custom templates that skip the_content(), builder layouts,
	 * and aggressive caches all fail silently otherwise. The rendered output
	 * carries a `data-vakanssi-jobs="N"` marker (see Shortcodes::render_jobs).
	 *
	 * @param bool $force Check even when the stored verdict is under
	 *                    {@see self::VERIFY_FRESH_FOR} seconds old.
	 * @return array{status: string, count: int, page: int, checked?: int} status is one of
	 *               'none' (no published careers page), 'ok', 'missing'
	 *               (page renders, marker absent), 'unreachable' (loopback
	 *               failed — NOT proof of a broken page). An 'unreachable'
	 *               result also carries `transport`: true when the site did
	 *               not answer at all, false for an HTTP error status.
	 */
	public function verify_careers_page( $force = false ) {
		$verdict = $this->careers_verdict();
		$fresh   = isset( $verdict['checked'] ) && (int) $verdict['checked'] > time() - self::VERIFY_FRESH_FOR;
		if ( 'none' === $verdict['status'] || ( ! $force && 'unchecked' !== $verdict['status'] && $fresh ) ) {
			return $verdict;
		}
		$page_id = (int) $verdict['page'];

		// Loopback like core's cron spawner does: our own site, so SSL is not
		// verified unless the site turns it on through core's
		// https_local_ssl_verify filter (local/staging certs would fail the
		// check, not the page).
		$response = self::loopback_get( (string) get_permalink( $page_id ) );

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			$result = array(
				'status'    => 'unreachable',
				'count'     => 0,
				'page'      => $page_id,
				// The site did not answer at all (timeout, refused): the home
				// page check would fail the same way, so it is not tried.
				'transport' => is_wp_error( $response ),
			);
		} elseif ( preg_match( '/data-vakanssi-jobs="(\d+)"/', (string) wp_remote_retrieve_body( $response ), $m ) ) {
			$result = array(
				'status' => 'ok',
				'count'  => (int) $m[1],
				'page'   => $page_id,
			);
		} else {
			$result = array(
				'status' => 'missing',
				'count'  => 0,
				'page'   => $page_id,
			);
		}

		$result['checked'] = time();
		// Deleted first: set_transient() with no expiry keeps an existing
		// timeout row (1.3.5 and earlier stored this for a minute).
		delete_transient( self::VERIFY_TRANSIENT );
		set_transient( self::VERIFY_TRANSIENT, $result );

		return $result;
	}

	/**
	 * GET one of this site's own pages, as the careers-page check and the
	 * home-page link check ({@see CareersPageReach::measure()}) both do.
	 *
	 * Loopback like core's cron spawner does: our own site, so SSL is not
	 * verified unless the site turns it on through core's
	 * https_local_ssl_verify filter (local/staging certs would fail the check,
	 * not the page).
	 *
	 * @param string $page_url A page on this site (the careers page, or the home page).
	 * @return array|\WP_Error wp_remote_get() result.
	 */
	public static function loopback_get( $page_url ) {
		return wp_remote_get(
			$page_url,
			array(
				'timeout'   => 8,
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own loopback filter, applied as wp-includes/cron.php applies it; the URL is this site's.
				'sslverify' => apply_filters( 'https_local_ssl_verify', false, $page_url ),
			)
		);
	}

	/**
	 * The cached careers-page verdict, without checking the page.
	 *
	 * What the done step renders, so showing that step sends no request and
	 * writes nothing. The check itself ({@see verify_careers_page()}) runs
	 * from the final POST before it redirects to the done step, and from the
	 * done step's nonce-checked check link.
	 *
	 * @return array{status: string, count: int, page: int, checked?: int}
	 *               status is 'none' (no published careers page), 'unchecked'
	 *               (no verdict is stored for the connected page), or a
	 *               stored 'ok', 'missing' or 'unreachable' with `checked`,
	 *               the Unix time it was measured.
	 */
	public function careers_verdict() {
		$page_id = (int) vakanssi_option( self::CAREERS_OPTION, 0 );
		if ( $page_id <= 0 || 'publish' !== get_post_status( $page_id ) ) {
			return array(
				'status' => 'none',
				'count'  => 0,
				'page'   => 0,
			);
		}

		$cached = get_transient( self::VERIFY_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['page'], $cached['status'] ) && $page_id === $cached['page'] ) {
			return $cached;
		}

		return array(
			'status' => 'unchecked',
			'count'  => 0,
			'page'   => $page_id,
		);
	}

	/**
	 * Install the sample dataset when the step's checkbox was ticked.
	 *
	 * @param array<string, mixed> $input Unslashed, sanitize_text_field()'d field
	 *                                     values from {@see self::posted_fields()}
	 *                                     when called from handle(). Never pass
	 *                                     slashed $_POST here.
	 * @return array<string, mixed>|\WP_Error|int Seed summary, or 0 when not requested.
	 */
	public function maybe_seed_sample( array $input ) {
		if ( empty( $input['install_sample'] ) ) {
			return 0;
		}

		return ( new SampleContent() )->seed();
	}

	/**
	 * Mark onboarding complete.
	 *
	 * @return void
	 */
	public function complete() {
		vakanssi_update_option( 'onboarded', true );

		// The wizard has delivered these messages itself (the Welcome scan and
		// the receipt), so they must not come back as dashboard notices a
		// second later.
		PermalinkConflicts::forget_autoselected();

		if ( $this->import_step_available() && array() === $this->finished_imports()
			&& class_exists( \Vakanssi\Modules\Import\ImportPage::class ) && get_current_user_id() > 0 ) {
			\Vakanssi\Modules\Import\ImportPage::snooze_notice( get_current_user_id(), 7 * DAY_IN_SECONDS );
		}
	}

	/**
	 * Redirect to a wizard step and exit.
	 *
	 * Only handle() calls this, after its nonce and capability checks. On the
	 * way to the done step it runs the careers-page check and the home-page
	 * link check first (loopback requests; a result from the last minute is
	 * reused), because the done step itself only reads the stored verdicts.
	 *
	 * @param int                   $step Step number.
	 * @param array<string, string> $args Extra query args (e.g. error code).
	 * @return void
	 */
	private function redirect_to_step( $step, array $args = array() ) {
		if ( self::STEPS === (int) $step ) {
			$verdict = $this->verify_careers_page();
			CareersPageReach::measure( (int) vakanssi_option( self::CAREERS_OPTION, 0 ), false, ! empty( $verdict['transport'] ) );
		}

		wp_safe_redirect(
			add_query_arg(
				array_merge(
					array(
						'page' => self::SLUG,
						'step' => (int) $step,
					),
					$args
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Rendering                                                             */
	/* --------------------------------------------------------------------- */

	/**
	 * Full-screen takeover: print the wizard document and stop wp-admin from
	 * rendering any of its own chrome. Runs on `load-{page_hook}`.
	 *
	 * @return void
	 */
	public function takeover() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		// (int), not absint(), for the same reason as handle(): absint( -6 ) is
		// step 6. render_document() clamps to 1..STEPS.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation, no state change.
		$step = isset( $_GET['step'] ) ? (int) $_GET['step'] : 1;

		$this->render_document( $step );
		exit;
	}

	/**
	 * Fallback page callback. Unreachable in practice — the `load-` takeover
	 * exits first — but WordPress requires a render callback.
	 *
	 * @return void
	 */
	public function render() {
		printf(
			'<div class="wrap"><p><a href="%s">%s</a></p></div>',
			esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ),
			esc_html__( 'Open the Vakanssi setup wizard', 'vakanssi' )
		);
	}

	/**
	 * Print the complete standalone wizard document for a step.
	 *
	 * @param int $step Step number (clamped to 1..STEPS).
	 * @return void
	 */
	public function render_document( $step ) {
		$step = max( 1, min( self::STEPS, (int) $step ) );

		// The import step only exists when there is source data to offer.
		if ( 4 === $step && ! $this->import_step_available() ) {
			$step = 5;
		}

		// The takeover renders on load-{hook}, before admin_enqueue_scripts, so
		// the brand-token handle must be registered here for the dependency to
		// resolve (wp_print_styles prints dependencies first).
		( new DesignTokens() )->register_style();
		wp_register_style( 'vakanssi-setup', VAKANSSI_PLUGIN_URL . 'assets/css/setup.css', array( DesignTokens::HANDLE ), VAKANSSI_VERSION );
		wp_register_script( 'vakanssi-setup', VAKANSSI_PLUGIN_URL . 'assets/js/setup.js', array(), VAKANSSI_VERSION, true );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<title><?php esc_html_e( 'Set up Vakanssi', 'vakanssi' ); ?></title>
		<?php wp_print_styles( array( 'vakanssi-setup' ) ); ?>
</head>
<body class="vakanssi-setup-body">
	<header class="hp-header">
		<span class="hp-brand"><span class="hp-brand-mark" aria-hidden="true"><svg viewBox="0 0 43 48" xmlns="http://www.w3.org/2000/svg" focusable="false"><circle fill="#f59e0b" cx="21.4" cy="8.1" r="8.1"/><path fill="none" stroke="#0d9488" stroke-linecap="round" stroke-linejoin="round" stroke-width="10.3" d="M5.1 24.4l16.2 18.4 16.2-18.4"/></svg></span> Vakanssi</span>
		<a class="hp-exit" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::MENU_SLUG ) ); ?>"><?php esc_html_e( 'Exit setup', 'vakanssi' ); ?></a>
	</header>
	<main class="hp-main">
		<?php $this->render_steps_nav( $step ); ?>
		<div class="hp-card">
			<?php
			switch ( $step ) {
				case 1:
					$this->render_step_welcome();
					break;
				case 2:
					$this->render_step_company();
					break;
				case 3:
					$this->render_step_careers();
					break;
				case 4:
					$this->render_step_import();
					break;
				case 5:
					$this->render_step_sender();
					break;
				default:
					$this->render_step_done();
					break;
			}
			?>
		</div>
	</main>
		<?php wp_print_scripts( array( 'vakanssi-setup' ) ); ?>
</body>
</html>
		<?php
	}

	/**
	 * Render the step progress indicator.
	 *
	 * @param int $current Current step.
	 * @return void
	 */
	private function render_steps_nav( $current ) {
		// Canonical step numbers are stable (deep links rely on them); the
		// DISPLAYED numbers are ordinal positions, so hiding the conditional
		// import step never shows a gap in the rail.
		$labels = array(
			1 => __( 'Welcome', 'vakanssi' ),
			2 => __( 'Company', 'vakanssi' ),
			3 => __( 'Careers page', 'vakanssi' ),
			4 => __( 'Import', 'vakanssi' ),
			5 => __( 'Emails', 'vakanssi' ),
			6 => __( 'Finish', 'vakanssi' ),
		);
		if ( ! $this->import_step_available() ) {
			unset( $labels[4] );
		}

		// A step behind the cursor is "done" only when its outcome exists.
		// The two skippable steps otherwise show as skipped, never as ticked:
		// a rail that ticks "Careers page" above a receipt saying "No careers
		// page yet" is lying.
		$skipped = array(
			3 => $current > 3 && ! $this->has_careers_page(),
			4 => $current > 4 && $this->import_step_available() && array() === $this->finished_imports(),
		);

		$ordinal = 0;
		echo '<nav aria-label="' . esc_attr__( 'Setup progress', 'vakanssi' ) . '"><ol class="hp-steps">';
		foreach ( $labels as $num => $label ) {
			++$ordinal;
			$class = '';
			$state = '';
			$dot   = (string) (int) $ordinal;
			if ( $num === $current ) {
				$class = 'is-active';
			} elseif ( ! empty( $skipped[ $num ] ) ) {
				$class = 'is-skipped';
				$state = '<span class="hp-visually-hidden">' . esc_html__( '(skipped)', 'vakanssi' ) . '</span>';
				$dot   = '';
			} elseif ( $num < $current ) {
				$class = 'is-done';
				$state = '<span class="hp-visually-hidden">' . esc_html__( '(completed)', 'vakanssi' ) . '</span>';
				$dot   = '&#10003;';
			}
			printf(
				'<li class="%1$s"%2$s><span class="hp-step-dot" aria-hidden="true">%3$s</span><span class="hp-step-label">%4$s</span>%5$s</li>',
				esc_attr( $class ),
				$num === $current ? ' aria-current="step"' : '',
				wp_kses( $dot, array() ), // An integer, an entity, or ''; the empty allowlist strips tags while preserving the numeric entity.
				esc_html( $label ),
				wp_kses_post( $state ) // Built above from escaped parts; wp_kses_post() re-verifies the wrapping span.
			);
		}
		echo '</ol></nav>';
	}

	/**
	 * Whether a published careers page is connected.
	 *
	 * @return bool
	 */
	private function has_careers_page() {
		$id = (int) vakanssi_option( self::CAREERS_OPTION, 0 );

		return $id > 0 && 'publish' === get_post_status( $id );
	}

	/**
	 * Import sources whose run has finished, as receipt lines.
	 *
	 * @return string[]
	 */
	private function finished_imports() {
		if ( ! class_exists( \Vakanssi\Modules\Import\ImportRunner::class ) ) {
			return array();
		}
		$runner = new \Vakanssi\Modules\Import\ImportRunner();
		$lines  = array();
		foreach ( $this->import_sources() as $source ) {
			$state = $runner->state( $source['key'] );
			if ( isset( $state['phase'] ) && 'done' === $state['phase'] ) {
				$lines[] = sprintf(
					/* translators: 1: jobs count, 2: applications count, 3: source plugin name. */
					__( '%1$s jobs and %2$s applications imported from %3$s', 'vakanssi' ),
					number_format_i18n( (int) $state['jobs_imported'] ),
					number_format_i18n( (int) $state['apps_imported'] ),
					$source['label']
				);
			}
		}

		return $lines;
	}

	/**
	 * Open a wizard form for a step.
	 *
	 * @param int $step Step number.
	 * @return void
	 */
	private function open_form( $step ) {
		printf(
			'<form method="post" action="%s"><input type="hidden" name="action" value="vakanssi_onboarding" /><input type="hidden" name="step" value="%d" />',
			esc_url( admin_url( 'admin-post.php' ) ),
			(int) $step
		);
		wp_nonce_field( 'vakanssi_onboarding' );
	}

	/**
	 * Primary / secondary action row.
	 *
	 * Order is fixed on every step: primary, an optional secondary submit,
	 * Back beside them, and Skip alone at the inline end.
	 *
	 * @param string $continue_label Primary button label.
	 * @param int    $back_step      Step for the Back link (0 for none).
	 * @param string $skip_label     Optional skip-link label ('' for none).
	 * @param int    $skip_step      Step the skip link jumps to.
	 * @param string $primary_name   Name attribute for the primary button ('' for none).
	 * @param string $primary_value  Value attribute for the primary button, paired with $primary_name.
	 * @return void
	 */
	private function actions_row( $continue_label, $back_step = 0, $skip_label = '', $skip_step = 0, $primary_name = '', $primary_value = '' ) {
		echo '<div class="hp-actions">';
		printf(
			'<button type="submit" class="hp-btn-primary"%s>%s</button>',
			'' !== $primary_name
				? ' name="' . esc_attr( $primary_name ) . '" value="' . esc_attr( $primary_value ) . '"'
				: '',
			esc_html( $continue_label )
		);
		if ( $back_step > 0 ) {
			printf(
				'<a class="hp-btn-link" href="%s">%s</a>',
				esc_url( $this->step_url( $back_step ) ),
				esc_html__( 'Back', 'vakanssi' )
			);
		}
		if ( '' !== $skip_label && $skip_step > 0 ) {
			printf(
				'<a class="hp-btn-link hp-btn-skip" href="%s">%s</a>',
				esc_url( $this->step_url( $skip_step ) ),
				esc_html( $skip_label )
			);
		}
		echo '</div>';
	}

	/**
	 * URL of a wizard step.
	 *
	 * @param int $step Step number.
	 * @return string
	 */
	private function step_url( $step ) {
		return add_query_arg(
			array(
				'page' => self::SLUG,
				'step' => (int) $step,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * The error code passed back by handle(), if any.
	 *
	 * @return string
	 */
	private function error_code() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only error code from our own redirect.
		return isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';
	}

	/**
	 * Render an inline field error when the code matches.
	 *
	 * @param string $field   Field/error code.
	 * @param string $message Message to show.
	 * @return void
	 */
	private function field_error( $field, $message ) {
		if ( $this->error_code() !== $field ) {
			return;
		}
		printf(
			'<p class="hp-field-error" id="hp-error-%s" role="alert">%s</p>',
			esc_attr( $field ),
			esc_html( $message )
		);
	}

	/**
	 * Print the aria attributes tying a field to its inline error.
	 *
	 * @param string $field Field/error code.
	 * @return void
	 */
	private function print_error_aria( $field ) {
		if ( $this->error_code() !== $field ) {
			return;
		}

		printf( ' aria-invalid="true" aria-describedby="hp-error-%s"', esc_attr( $field ) );
	}

	/**
	 * Step 1: company & job URLs.
	 *
	 * @return void
	 */
	private function render_step_company() {
		$name = (string) vakanssi_setting( 'company_name', '' );
		if ( '' === $name ) {
			$name = get_bloginfo( 'name' );
		}
		$base      = PermalinkBase::base();
		$conflicts = PermalinkBase::conflicts( $base );
		$free      = PermalinkBase::first_free();
		$accent    = Branding::accent();
		$palette   = Branding::palette( $accent );
		$presets   = self::brand_presets();
		?>
		<h1><?php esc_html_e( 'How candidates will see you', 'vakanssi' ); ?></h1>
		<p class="hp-lede"><?php esc_html_e( 'Candidates see this name and colour everywhere they meet you. Change either later in Settings → General.', 'vakanssi' ); ?></p>
		<?php $this->open_form( 2 ); ?>
			<div class="hp-field">
				<label for="hp_company_name"><?php esc_html_e( 'Company name', 'vakanssi' ); ?></label>
				<input type="text" id="hp_company_name" name="company_name" value="<?php echo esc_attr( $name ); ?>" required<?php $this->print_error_aria( 'company_name' ); ?> />
				<?php $this->field_error( 'company_name', __( 'Enter your company name.', 'vakanssi' ) ); ?>
			</div>

			<fieldset class="hp-field hp-brand-field" data-hp-brand-field>
				<legend class="hp-legend"><?php esc_html_e( 'Brand colour', 'vakanssi' ); ?></legend>
				<?php
				// No preview: a picture of a button is a button that lies. The swatch
				// row is the whole control; one line says where the colour goes, and
				// a note appears only when a pale pick will be darkened.
				?>
				<div class="hp-swatchbar">
					<div class="hp-swatches" role="radiogroup" aria-label="<?php esc_attr_e( 'Brand colour presets', 'vakanssi' ); ?>">
						<?php foreach ( $presets as $hex => $label ) : ?>
							<label class="hp-swatch" style="--sw:<?php echo esc_attr( $hex ); ?>">
								<input type="radio" name="brand_color" value="<?php echo esc_attr( $hex ); ?>" <?php checked( $accent, $hex ); ?> />
								<span class="hp-swatch-dot" aria-hidden="true"></span>
								<span class="hp-visually-hidden"><?php echo esc_html( $label ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>
					<label class="hp-swatch-custom">
						<span class="hp-visually-hidden"><?php esc_html_e( 'Custom colour (hex)', 'vakanssi' ); ?></span>
						<input type="color" class="hp-swatch-picker" value="<?php echo esc_attr( $accent ); ?>" aria-label="<?php esc_attr_e( 'Pick any colour', 'vakanssi' ); ?>" />
						<input type="text" name="brand_color_custom" class="hp-swatch-hex" value="" placeholder="<?php echo esc_attr( $accent ); ?>" pattern="#?([0-9a-fA-F]{3}|[0-9a-fA-F]{6})" inputmode="text" autocomplete="off" spellcheck="false" />
					</label>
				</div>
				<p class="hp-hint"><?php esc_html_e( 'Used on your careers page, job pages, the application form and every candidate email.', 'vakanssi' ); ?></p>
				<?php
				// The darkening note: shown when the stored colour is paler than the
				// one that will actually be used; setup.js keeps it in step live.
				/* translators: %s: hex colour that will be used. */
				$darken_tpl = __( 'We’ll use %s so button text stays readable.', 'vakanssi' );
				$darkened   = $palette['accent'] !== $accent;
				?>
				<p class="hp-hint hp-hint--note" data-hp-darken-note data-template="<?php echo esc_attr( $darken_tpl ); ?>"<?php echo $darkened ? '' : ' hidden'; ?>>
					<?php
					if ( $darkened ) {
						echo esc_html( sprintf( $darken_tpl, $palette['accent'] ) );
					}
					?>
				</p>
			</fieldset>

			<?php if ( array() !== $conflicts && ( '' === $free || $free === $base ) ) : ?>
				<?php // Nothing free to move to: the wizard cannot fix this one itself, so it stays an alert. ?>
				<p class="hp-field-error" role="alert">
					<?php
					printf(
						/* translators: %s: what uses the base, e.g. the page “Jobs”. */
						esc_html__( 'This URL base is already used by %s, so job links currently 404. Pick a different base under Settings → Jobs & Careers → Job URLs.', 'vakanssi' ),
						esc_html( PermalinkConflicts::describe( $conflicts ) )
					);
					?>
				</p>
			<?php elseif ( array() !== $conflicts ) : ?>
				<?php
				// Continue resolves this itself (save_company() moves the base),
				// so it is a note, not an alarm: a red error with a manual link
				// over an action the wizard performs anyway would be a lie by tone.
				// The Careers step then shows the resulting addresses.
				?>
				<div class="hp-panel hp-panel--note" role="status">
					<p>
						<?php
						printf(
							/* translators: 1: URL base the wizard will switch to, 2: current URL base, 3: what uses it, e.g. the page “Jobs”. */
							esc_html__( 'Job links will use /%1$s/ instead of /%2$s/, which is already used by %3$s. Change it any time under Settings → Jobs & Careers → Job URLs.', 'vakanssi' ),
							esc_html( $free ),
							esc_html( $base ),
							esc_html( PermalinkConflicts::describe( $conflicts ) )
						);
						?>
					</p>
				</div>
			<?php endif; ?>
			<?php $this->actions_row( __( 'Continue', 'vakanssi' ), 1 ); ?>
		</form>
		<?php
	}

	/**
	 * Preset brand colours offered on the Company step. Each already clears
	 * 4.5:1 on white; the custom picker is for everything else.
	 *
	 * @return array<string, string> hex => label.
	 */
	public static function brand_presets() {
		return array(
			Branding::DEFAULT_ACCENT => __( 'Teal', 'vakanssi' ),
			'#1d4ed8'                => __( 'Blue', 'vakanssi' ),
			'#6d28d9'                => __( 'Violet', 'vakanssi' ),
			'#be123c'                => __( 'Rose', 'vakanssi' ),
			'#b45309'                => __( 'Amber', 'vakanssi' ),
			'#1f2937'                => __( 'Ink', 'vakanssi' ),
		);
	}


	/**
	 * Step 2: sender identity.
	 *
	 * @return void
	 */
	private function render_step_sender() {
		$settings  = (array) get_option( EmailTemplates::OPTION, array() );
		$company   = (string) vakanssi_setting( 'company_name', '' );
		$from_name = isset( $settings['from_name'] ) && '' !== $settings['from_name'] ? $settings['from_name'] : ( '' !== $company ? $company : get_bloginfo( 'name' ) );

		$from_email = isset( $settings['from_email'] ) && '' !== $settings['from_email'] ? $settings['from_email'] : get_option( 'admin_email' );
		$notify     = isset( $settings['notify_email'] ) && '' !== $settings['notify_email'] ? $settings['notify_email'] : get_option( 'admin_email' );
		$site_host  = self::bare_host( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$from_host  = self::bare_host( (string) substr( strrchr( (string) $from_email, '@' ), 1 ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only outcome of the nonce-checked test send.
		$test = isset( $_GET['test'] ) ? sanitize_key( wp_unslash( $_GET['test'] ) ) : '';
		?>
		<h1><?php esc_html_e( 'Where should candidate emails come from?', 'vakanssi' ); ?></h1>
		<p class="hp-lede"><?php esc_html_e( 'Applicants get a confirmation when they apply, and your team is told about each new application. Fine-tune the templates later under Hiring → Settings → Emails.', 'vakanssi' ); ?></p>
		<?php $this->open_form( 5 ); ?>
			<?php // Enter in any field must Continue, not fire the test send, which is the first submit in DOM order otherwise. ?>
			<button type="submit" class="hp-visually-hidden" tabindex="-1" aria-hidden="true"><?php esc_html_e( 'Continue', 'vakanssi' ); ?></button>
			<fieldset class="hp-field hp-sender">
				<legend class="hp-legend"><?php esc_html_e( 'Sender candidates see', 'vakanssi' ); ?></legend>
				<div class="hp-two">
					<div class="hp-field hp-field--tight">
						<label for="hp_from_name" class="hp-sublabel"><?php esc_html_e( 'Name', 'vakanssi' ); ?></label>
						<input type="text" id="hp_from_name" name="from_name" value="<?php echo esc_attr( $from_name ); ?>" />
					</div>
					<div class="hp-field hp-field--tight">
						<label for="hp_from_email" class="hp-sublabel"><?php esc_html_e( 'Email', 'vakanssi' ); ?></label>
						<input type="email" id="hp_from_email" name="from_email" value="<?php echo esc_attr( $from_email ); ?>" data-site-host="<?php echo esc_attr( $site_host ); ?>" data-invalid-message="<?php esc_attr_e( 'Please enter a valid email address.', 'vakanssi' ); ?>" required<?php $this->print_error_aria( 'from_email' ); ?> />
						<?php $this->field_error( 'from_email', __( 'Enter a valid email address to send from.', 'vakanssi' ) ); ?>
					</div>
				</div>
				<?php
				// Rendered whenever the from-domain differs from the site's; setup.js
				// keeps it in step on blur. Hidden (not removed) when they match so
				// the JS has a node to fill. Mail "from" another domain than the
				// sending host is what most often lands candidate mail in spam.
				$mismatch = '' !== $from_host && '' !== $site_host && ! self::same_domain( $from_host, $site_host );
				/* translators: 1: the from-address domain, 2: the site's domain. */
				$domain_template = __( '%1$s is a different domain than %2$s, so this mail often lands in spam. If you can, use an address at %2$s.', 'vakanssi' );
				?>
				<p class="hp-hint hp-hint--warn" data-hp-domain-hint data-template="<?php echo esc_attr( $domain_template ); ?>"<?php echo $mismatch ? '' : ' hidden'; ?>>
					<?php
					if ( $mismatch ) {
						echo esc_html( sprintf( $domain_template, $from_host, $site_host ) );
					}
					?>
				</p>
			</fieldset>
			<div class="hp-field">
				<label for="hp_notify_email"><?php esc_html_e( 'Notify your team at', 'vakanssi' ); ?></label>
				<input type="email" id="hp_notify_email" name="notify_email" value="<?php echo esc_attr( $notify ); ?>" data-invalid-message="<?php esc_attr_e( 'Please enter a valid email address.', 'vakanssi' ); ?>" required<?php $this->print_error_aria( 'notify_email' ); ?> />
				<p class="hp-hint"><?php esc_html_e( 'New applications are announced here.', 'vakanssi' ); ?></p>
				<?php $this->field_error( 'notify_email', __( 'Enter a valid email address for notifications.', 'vakanssi' ) ); ?>
			</div>
			<div class="hp-testcard" role="group" aria-labelledby="hp-testcard-title">
				<div class="hp-testcard-text">
					<span class="hp-testcard-title" id="hp-testcard-title"><?php esc_html_e( 'Check delivery', 'vakanssi' ); ?></span>
					<span class="hp-testcard-desc">
						<?php
						printf(
							/* translators: %s: notification email address. */
							esc_html__( 'Sends a real, branded test to %s.', 'vakanssi' ),
							esc_html( $notify )
						);
						?>
					</span>
				</div>
				<button type="submit" class="hp-btn-secondary hp-btn-secondary--sm" name="send_test" value="1"><?php esc_html_e( 'Send a test', 'vakanssi' ); ?></button>
				<?php if ( 'sent' === $test ) : ?>
					<p class="hp-testcard-result" role="status"><span class="hp-pill-ok"><?php esc_html_e( 'Sent', 'vakanssi' ); ?></span> <?php esc_html_e( 'Check that inbox, and its spam folder.', 'vakanssi' ); ?></p>
				<?php elseif ( 'failed' === $test ) : ?>
					<p class="hp-testcard-result is-failed" role="alert"><span class="hp-pill-bad"><?php esc_html_e( 'Not sent', 'vakanssi' ); ?></span> <?php esc_html_e( 'Your site refused to send it. That usually means the host has no mail transport configured; an SMTP plugin (or your host’s mail service) fixes it.', 'vakanssi' ); ?></p>
				<?php endif; ?>
			</div>
			<?php $this->actions_row( __( 'Continue', 'vakanssi' ), $this->import_step_available() ? 4 : 3 ); ?>
		</form>
		<?php
	}

	/**
	 * A host without a leading www., lowercased, for domain comparison.
	 *
	 * @param string $host Host name.
	 * @return string
	 */
	private static function bare_host( $host ) {
		$host = strtolower( trim( (string) $host ) );

		return preg_replace( '/^www\./', '', $host );
	}

	/**
	 * Whether two bare hosts belong together for the deliverability hint:
	 * equal, or one is a subdomain of the other (careers.acme.com sends as
	 * jobs@acme.com happily).
	 *
	 * @param string $a Bare host.
	 * @param string $b Bare host.
	 * @return bool
	 */
	private static function same_domain( $a, $b ) {
		if ( $a === $b ) {
			return true;
		}
		return str_ends_with( $a, '.' . $b ) || str_ends_with( $b, '.' . $a );
	}

	/**
	 * Step 3: careers page.
	 *
	 * @return void
	 */
	private function render_step_careers() {
		$existing   = (int) vakanssi_option( self::CAREERS_OPTION, 0 );
		$has_page   = $existing > 0 && 'publish' === get_post_status( $existing );
		$trashed    = $existing > 0 && 'trash' === get_post_status( $existing );
		$pages      = get_pages(
			array(
				'post_status' => 'publish',
				'number'      => 500,
			)
		);
		$candidates = $has_page ? array() : self::find_candidate_pages( $pages );
		$mode       = ( $has_page || array() !== $candidates ) ? 'existing' : ( $trashed ? 'restore' : 'create' );
		$preselect  = $has_page ? $existing : ( array() !== $candidates ? (int) $candidates[0]->ID : 0 );
		// A refusal about the picked page reopens that card with that page
		// selected: its message lives inside the card, which the step's script
		// hides while another option is checked.
		if ( array() !== $pages && in_array( $this->error_code(), self::EXISTING_PAGE_ERRORS, true ) ) {
			$mode   = 'existing';
			$picked = absint( get_transient( self::PICKED_TRANSIENT . get_current_user_id() ) );
			if ( $picked && in_array( $picked, array_map( 'intval', wp_list_pluck( $pages, 'ID' ) ), true ) ) {
				$preselect = $picked;
			}
		}
		// A validation bounce carries the typed title back so the user's input
		// survives the redirect.
		// Unslashed once, here. rawurldecode() runs LAST: it only ever decodes
		// this plugin's own already-sanitised, already-percent-encoded redirect
		// value (see handle()'s rawurlencode( $input['careers_title'] )), so it
		// introduces no unsanitised bytes; the value is escaped again with
		// esc_attr() at every render site below regardless.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only echo of the user's own bounced input, not a state change.
		$typed = isset( $_GET['careers_title'] ) ? rawurldecode( sanitize_text_field( wp_unslash( $_GET['careers_title'] ) ) ) : '';
		?>
		<h1><?php esc_html_e( 'Where should candidates browse your jobs?', 'vakanssi' ); ?></h1>
		<p class="hp-lede">
			<?php
			// Deliberately says nothing about the archive path. Choosing a page
			// here TURNS THAT ARCHIVE OFF; the "Resulting addresses" block below
			// says exactly what the choice produces, once.
			esc_html_e( 'Pick the page that lists your open roles. Each job also gets its own page.', 'vakanssi' );
			?>
		</p>
		<?php $this->open_form( 3 ); ?>
			<?php
			// Cards in order of likelihood: Connect first when there is something
			// to connect (with the one recommendation as a badge on the card),
			// otherwise Create first; Restore only when a trashed page exists.
			$recommended = array() !== $candidates && ! $has_page;
			$order       = $recommended || $has_page ? array( 'existing', 'create' ) : array( 'create', 'existing' );
			if ( $trashed ) {
				$order[] = 'restore';
			}
			foreach ( $order as $choice ) :
				if ( 'existing' === $choice ) :
					// The title names the preselected page: the recommended one,
					// unless a refusal reopened the step on the page the user picked.
					/* translators: %s: page title. */
					$connect_tpl = __( 'Connect “%s”', 'vakanssi' );
					$title       = $recommended
						? sprintf( $connect_tpl, get_the_title( $preselect ) )
						: __( 'Use an existing page', 'vakanssi' );
					$desc        = $recommended
						? __( 'Already looks like your careers page. Keeps its address, menu links and search ranking; we’ll add the jobs list if it isn’t there yet.', 'vakanssi' )
						: __( 'We’ll add the jobs list to it if it isn’t there yet, and it becomes your jobs page.', 'vakanssi' );
					?>
					<div class="hp-choice">
						<input type="radio" name="careers_mode" value="existing" id="hp_mode_existing" aria-labelledby="hp_mode_existing_title" aria-describedby="hp_mode_existing_desc" <?php checked( 'existing' === $mode ); ?> <?php disabled( array() === $pages ); ?> />
						<div class="hp-choice-body">
							<label for="hp_mode_existing" id="hp_mode_existing_title" class="hp-choice-title">
								<span data-hp-connect-title data-template="<?php echo esc_attr( $connect_tpl ); ?>" data-recommended="<?php echo esc_attr( $recommended ? (string) $candidates[0]->ID : '' ); ?>"><?php echo esc_html( $title ); ?></span>
								<?php if ( $recommended ) : ?>
									<span class="hp-badge hp-badge--amber" data-hp-recommended-badge<?php echo (int) $candidates[0]->ID !== $preselect ? ' hidden' : ''; ?>><?php esc_html_e( 'Recommended', 'vakanssi' ); ?></span>
								<?php endif; ?>
							</label>
							<span class="hp-choice-desc" id="hp_mode_existing_desc"><?php echo esc_html( $desc ); ?></span>
							<?php if ( array() !== $pages ) : ?>
								<div class="hp-field hp-choice-extra">
									<label for="hp_careers_page"><?php esc_html_e( 'Page', 'vakanssi' ); ?></label>
									<?php if ( count( $pages ) > 15 ) : ?>
										<input type="search" id="hp_careers_filter" class="hp-picker-filter" hidden placeholder="<?php esc_attr_e( 'Type to filter pages…', 'vakanssi' ); ?>" aria-label="<?php esc_attr_e( 'Filter the page list', 'vakanssi' ); ?>" autocomplete="off" />
									<?php endif; ?>
									<select id="hp_careers_page" name="careers_page">
										<?php foreach ( $pages as $page ) : ?>
											<?php
											// data-base carries the job base this page's slug would
											// adopt (server-computed, same rules as save), so the
											// addresses block can re-render on change without JS
											// re-implementing the guards.
											$page_slug = sanitize_title( (string) $page->post_name );
											$adopt     = $this->adoptable_base( $page_slug );
											?>
											<option value="<?php echo esc_attr( (string) $page->ID ); ?>" data-url="<?php echo esc_url( (string) get_permalink( $page ) ); ?>" data-base="<?php echo esc_attr( $adopt ); ?>" <?php selected( $preselect === (int) $page->ID ); ?>><?php echo esc_html( get_the_title( $page ) . ' (' . (string) wp_parse_url( (string) get_permalink( $page ), PHP_URL_PATH ) . ')' ); ?></option>
										<?php endforeach; ?>
									</select>
									<?php $this->field_error( 'careers_page_invalid', self::careers_error_message( 'careers_page_invalid' ) ); ?>
									<?php $this->field_error( 'careers_page_not_editable', self::careers_error_message( 'careers_page_not_editable' ) ); ?>
								</div>
							<?php endif; ?>
						</div>
					</div>
					<?php
				elseif ( 'create' === $choice ) :
					?>
					<div class="hp-choice">
						<input type="radio" name="careers_mode" value="create" id="hp_mode_create" aria-labelledby="hp_mode_create_title" aria-describedby="hp_mode_create_desc" <?php checked( 'create' === $mode ); ?> />
						<div class="hp-choice-body">
							<label for="hp_mode_create" id="hp_mode_create_title" class="hp-choice-title"><?php esc_html_e( 'Create a new page', 'vakanssi' ); ?></label>
							<span class="hp-choice-desc" id="hp_mode_create_desc"><?php esc_html_e( 'A published page with your open roles. It becomes your jobs page.', 'vakanssi' ); ?></span>
							<div class="hp-field hp-choice-extra">
								<label for="hp_careers_title"><?php esc_html_e( 'Page title', 'vakanssi' ); ?></label>
								<input type="text" id="hp_careers_title" name="careers_title" value="<?php echo '' !== $typed ? esc_attr( $typed ) : esc_attr__( 'Careers', 'vakanssi' ); ?>"<?php $this->print_error_aria( 'careers_slug_exists' ); ?><?php $this->print_error_aria( 'careers_slug_reserved' ); ?> />
								<?php $this->field_error( 'careers_slug_exists', self::careers_error_message( 'careers_slug_exists' ) ); ?>
								<?php $this->field_error( 'careers_slug_reserved', self::careers_error_message( 'careers_slug_reserved' ) ); ?>
								<?php $this->field_error( 'careers_failed', self::careers_error_message( 'careers_failed' ) ); ?>
							</div>
						</div>
					</div>
					<?php
				else :
					?>
					<div class="hp-choice">
						<input type="radio" name="careers_mode" value="restore" id="hp_mode_restore" aria-labelledby="hp_mode_restore_title" aria-describedby="hp_mode_restore_desc" <?php checked( 'restore' === $mode ); ?> />
						<div class="hp-choice-body">
							<label for="hp_mode_restore" id="hp_mode_restore_title" class="hp-choice-title"><?php esc_html_e( 'Restore your previous careers page', 'vakanssi' ); ?></label>
							<span class="hp-choice-desc" id="hp_mode_restore_desc">
								<?php
								printf(
									/* translators: %s: page title. */
									esc_html__( '“%s” is in the trash. Restoring it brings back its address and content instead of starting over.', 'vakanssi' ),
									esc_html( get_the_title( $existing ) )
								);
								?>
							</span>
						</div>
					</div>
					<?php
				endif;
			endforeach;
			?>
			<?php $this->field_error( 'careers_cannot_publish', self::careers_error_message( 'careers_cannot_publish' ) ); ?>
			<?php $this->field_error( 'careers_cannot_restore', self::careers_error_message( 'careers_cannot_restore' ) ); ?>
			<?php
			// With no page to list there is no picker to hold a page error, so
			// it shows here instead of nowhere.
			if ( array() === $pages ) {
				foreach ( self::EXISTING_PAGE_ERRORS as $page_error ) {
					$this->field_error( $page_error, self::careers_error_message( $page_error ) );
				}
			}
			?>
			<?php $this->render_addresses_block( $mode, 'existing' === $mode ? $preselect : ( 'restore' === $mode ? $existing : 0 ), $typed ); ?>
			<?php $this->actions_row( __( 'Continue', 'vakanssi' ), 2, __( 'Skip for now', 'vakanssi' ), $this->import_step_available() ? 4 : 5 ); ?>
		</form>
		<?php
	}

	/**
	 * Print the fixed data-*-page / data-*-base attributes for choices whose
	 * outcome the client cannot derive from the controls (a trashed page to
	 * restore, a stored page that create mode reuses).
	 *
	 * @param array<string, array<string, string>> $fixed Keyed by careers_mode
	 *                                                     ('restore'|'create'), each a resulting-addresses array.
	 * @return void
	 */
	private function print_fixed_address_attrs( array $fixed ) {
		foreach ( $fixed as $key => $fixed_addresses ) {
			printf(
				' data-%1$s-page="%2$s" data-%1$s-base="%3$s"',
				esc_attr( $key ),
				esc_attr( $this->url_display_path( $fixed_addresses['page'] ) ),
				esc_attr( $fixed_addresses['base'] )
			);
		}
	}

	/**
	 * The "Resulting addresses" block on the Careers step: where the listing
	 * and each job will live for the currently selected choice, as two
	 * label + address rows. setup.js re-renders it on change from the data
	 * attributes; without JS it shows the server-selected choice's addresses.
	 *
	 * @param string $mode    Selected careers_mode.
	 * @param int    $page_id Selected page (existing/restore).
	 * @param string $typed   Bounced create-mode title ('' = default).
	 * @return void
	 */
	private function render_addresses_block( $mode, $page_id, $typed ) {
		$addresses = $this->resulting_addresses( $mode, $page_id, $typed );
		$home      = wp_parse_url( home_url( '/' ) );
		$home_path = untrailingslashit( isset( $home['path'] ) ? (string) $home['path'] : '' );
		// Whether page mode may adopt ANY new slug right now (the slug-independent
		// guards). Slug-dependent guards run per option server-side (data-base)
		// and, for a typed title, as a plain-ASCII check in setup.js.
		$adopt_ok = ! ( $this->has_published_jobs() && '' === (string) get_transient( PermalinkConflicts::AUTOSELECTED ) )
			&& empty( vakanssi_setting( 'disable_archive', false ) );

		// Choices whose outcome the client cannot derive from the controls get
		// their addresses precomputed here: a trashed page to restore, and a
		// stored page that create mode will reuse instead of the typed title.
		$fixed = array();
		if ( $page_id > 0 && 'trash' === get_post_status( $page_id ) ) {
			$fixed['restore'] = $this->resulting_addresses( 'restore', $page_id, '' );
		}
		$stored = (int) vakanssi_option( self::CAREERS_OPTION, 0 );
		if ( $stored > 0 && 'publish' === get_post_status( $stored ) ) {
			$fixed['create'] = $this->resulting_addresses( 'create', 0, '' );
		}
		?>
		<div class="hp-addresses" data-hp-addresses data-host="<?php echo esc_attr( self::url_authority( is_array( $home ) ? $home : array() ) . $home_path ); ?>" data-home-path="<?php echo esc_attr( $home_path ); ?>" data-base="<?php echo esc_attr( PermalinkBase::base() ); ?>" data-plain="<?php echo $this->plain_permalinks() ? '1' : '0'; ?>" data-adopt="<?php echo $adopt_ok ? '1' : '0'; ?>" data-placeholder="job-title"<?php $this->print_fixed_address_attrs( $fixed ); ?>>
			<span class="hp-addresses-label"><?php esc_html_e( 'Careers page', 'vakanssi' ); ?></span>
			<span class="hp-url" data-hp-address="page" aria-live="polite"><?php echo wp_kses_post( $this->url_pill( $addresses['page'], '' ) ); ?></span>
			<span class="hp-addresses-label"><?php esc_html_e( 'Each job', 'vakanssi' ); ?></span>
			<span class="hp-url" data-hp-address="job" aria-live="polite"><?php echo wp_kses_post( $this->url_pill( $addresses['job'], 'job-title' ) ); ?></span>
		</div>
		<p class="hp-hint">
			<?php
			if ( $this->plain_permalinks() ) {
				printf(
					/* translators: %s: link to Settings → Permalinks. */
					esc_html__( 'Your site is set to Plain permalinks, so these are query addresses. Pick any other option under %s and they become readable paths straight away.', 'vakanssi' ),
					'<a href="' . esc_url( admin_url( 'options-permalink.php' ) ) . '">' . esc_html__( 'Settings → Permalinks', 'vakanssi' ) . '</a>'
				);
			} else {
				printf(
					/* translators: %s: current job URL base, e.g. jobs. */
					esc_html__( 'The built-in listing at /%s/ turns off; your page takes its place. Change addresses later under Settings → Jobs & Careers → Job URLs.', 'vakanssi' ),
					esc_html( PermalinkBase::base() )
				);
			}
			?>
		</p>
		<?php
	}

	/**
	 * The path of a URL as the address pill shows it: relative to the site
	 * home (a subdirectory install shows `example.com/wp` as the domain part
	 * and `/careers/` as the path), query string included.
	 *
	 * @param string $url Absolute URL.
	 * @return string
	 */
	private function url_display_path( $url ) {
		$parts = wp_parse_url( $url );
		$path  = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
		$home  = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		if ( '' !== $home && 0 === strpos( $path, $home . '/' ) ) {
			$path = substr( $path, strlen( $home ) );
		}
		if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
			$path .= '?' . $parts['query'];
		}

		return $path;
	}

	/**
	 * host[:port] from parsed URL parts (a local site on a port stays honest).
	 *
	 * @param array<string, mixed> $parts wp_parse_url() output.
	 * @return string
	 */
	private static function url_authority( array $parts ) {
		$host = isset( $parts['host'] ) ? (string) $parts['host'] : '';
		if ( isset( $parts['port'] ) && '' !== (string) $parts['port'] ) {
			$host .= ':' . (int) $parts['port'];
		}

		return $host;
	}

	/**
	 * Inner markup of an address pill: muted host, emphasised path, and an
	 * italic placeholder segment when the URL contains one.
	 *
	 * @param string $url         Absolute URL ('' renders an em-free "nothing yet").
	 * @param string $placeholder Segment to italicise (e.g. job-title), '' for none.
	 * @return string Escaped HTML.
	 */
	private function url_pill( $url, $placeholder = '' ) {
		if ( '' === $url ) {
			return '<span class="hp-url-domain">' . esc_html__( 'Nothing lists jobs yet', 'vakanssi' ) . '</span>';
		}
		$parts     = wp_parse_url( $url );
		$home_path = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		$domain    = self::url_authority( is_array( $parts ) ? $parts : array() ) . $home_path;
		$path      = $this->url_display_path( $url );
		$path_html = esc_html( $path );
		if ( '' !== $placeholder && false !== strpos( $path, $placeholder ) ) {
			$path_html = str_replace( esc_html( $placeholder ), '<i>' . esc_html( $placeholder ) . '</i>', $path_html );
		}

		return '<span class="hp-url-domain">' . esc_html( $domain ) . '</span><span class="hp-url-path">' . $path_html . '</span>';
	}

	/**
	 * Step 1: welcome — what we found on this site, and what happens next.
	 *
	 * @return void
	 */
	private function render_step_welcome() {
		$candidates = self::find_candidate_pages();
		$sources    = $this->import_sources();
		$autobase   = get_transient( PermalinkConflicts::AUTOSELECTED );
		$findings   = array();

		// Each finding: what we saw, what happens about it, and where (a tag
		// naming the step that handles it, or "Heads-up" when nothing does).
		if ( array() !== $candidates ) {
			$findings[] = array(
				'icon'  => 'page',
				'title' => sprintf(
					/* translators: %s: page title. */
					__( '“%s” looks like your careers page', 'vakanssi' ),
					get_the_title( $candidates[0] )
				),
				'text'  => __( 'We’ll offer to connect it instead of creating a duplicate.', 'vakanssi' ),
				'tag'   => __( 'Careers page step', 'vakanssi' ),
				'tone'  => '',
			);
		}
		foreach ( $sources as $source ) {
			$findings[] = array(
				'icon'  => 'plug',
				'title' => sprintf(
					/* translators: 1: source plugin name, 2: "N jobs", 3: "N applications". */
					__( '%1$s: %2$s, %3$s', 'vakanssi' ),
					$source['label'],
					/* translators: %s: number of jobs. */
					sprintf( _n( '%s job', '%s jobs', (int) $source['jobs'], 'vakanssi' ), number_format_i18n( $source['jobs'] ) ),
					/* translators: %s: number of applications. */
					sprintf( _n( '%s application', '%s applications', (int) $source['applications'], 'vakanssi' ), number_format_i18n( $source['applications'] ) )
				),
				'text'  => __( 'We’ll add an Import step so you can bring them across, CVs included, without touching the original data.', 'vakanssi' ),
				'tag'   => __( 'Import step', 'vakanssi' ),
				'tone'  => '',
			);
		}
		if ( is_string( $autobase ) && '' !== $autobase ) {
			$findings[] = array(
				'icon'  => 'link',
				'title' => sprintf(
					/* translators: %s: URL base, e.g. careers. */
					__( 'Job pages will live under /%s/', 'vakanssi' ),
					$autobase
				),
				// Name the base that clashed: activation records /jobs/, a
				// wizard move records the base the site was on.
				'text'  => '' === PermalinkConflicts::autoselected_from()
					? __( 'The address job pages used before is taken on this site. Change it anytime under Settings → Jobs & Careers → Job URLs.', 'vakanssi' )
					: sprintf(
						/* translators: %s: the URL base that was taken, e.g. jobs. */
						__( 'The /%s/ address is taken on this site. Change it anytime under Settings → Jobs & Careers → Job URLs.', 'vakanssi' ),
						PermalinkConflicts::autoselected_from()
					),
				'tag'   => __( 'Heads-up', 'vakanssi' ),
				'tone'  => 'amber',
			);
		}
		if ( '' === (string) get_privacy_policy_url() ) {
			// WordPress creates a DRAFT privacy page on install: the usual case is
			// "not published yet", not "none".
			$has_draft  = (int) get_option( 'wp_page_for_privacy_policy', 0 ) > 0;
			$findings[] = array(
				'icon'  => 'shield',
				'title' => $has_draft ? __( 'Your privacy policy page isn’t published yet', 'vakanssi' ) : __( 'No privacy policy page yet', 'vakanssi' ),
				'text'  => $has_draft
					? __( 'The consent line on the application form won’t link to it until you publish it (Settings → Privacy).', 'vakanssi' )
					: __( 'The consent line on the application form won’t link to one until you add it under Settings → Privacy.', 'vakanssi' ),
				'tag'   => __( 'Heads-up', 'vakanssi' ),
				'tone'  => 'amber',
			);
		}
		?>
		<h1><?php esc_html_e( 'Let’s get you hiring', 'vakanssi' ); ?></h1>
		<p class="hp-lede"><?php esc_html_e( 'Three short steps, about three minutes. Nothing is published without your OK.', 'vakanssi' ); ?></p>
		<?php // The rail above already numbers the steps; the strip names them, so no second numbering. ?>
		<ol class="hp-plan" role="list">
			<li class="hp-plan-step"><span class="hp-plan-n" aria-hidden="true"></span><b><?php esc_html_e( 'Your company', 'vakanssi' ); ?></b><span><?php esc_html_e( 'Name and brand colour', 'vakanssi' ); ?></span></li>
			<li class="hp-plan-step"><span class="hp-plan-n" aria-hidden="true"></span><b><?php esc_html_e( 'Careers page', 'vakanssi' ); ?></b><span><?php esc_html_e( 'Where candidates browse jobs', 'vakanssi' ); ?></span></li>
			<li class="hp-plan-step"><span class="hp-plan-n" aria-hidden="true"></span><b><?php esc_html_e( 'Emails', 'vakanssi' ); ?></b><span><?php esc_html_e( 'Sender and notifications', 'vakanssi' ); ?></span></li>
		</ol>
		<?php if ( array() !== $findings ) : ?>
			<p class="hp-panel-title hp-findings-title"><?php esc_html_e( 'We looked at your site first', 'vakanssi' ); ?></p>
			<ul class="hp-findings">
				<?php foreach ( $findings as $finding ) : ?>
					<li class="hp-finding">
						<span class="hp-finding-icon" aria-hidden="true"><?php echo wp_kses( self::finding_icon( $finding['icon'] ), Svg::icons() ); ?></span>
						<span class="hp-finding-text">
							<b><?php echo esc_html( $finding['title'] ); ?></b>
							<span><?php echo esc_html( $finding['text'] ); ?></span>
						</span>
						<span class="hp-finding-tag<?php echo 'amber' === $finding['tone'] ? ' is-amber' : ''; ?>"><?php echo esc_html( $finding['tag'] ); ?></span>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php else : ?>
			<p class="hp-fresh"><?php esc_html_e( 'Fresh site, clean start. This will be quick.', 'vakanssi' ); ?></p>
		<?php endif; ?>
		<?php $this->open_form( 1 ); ?>
			<?php $this->actions_row( __( 'Start setup', 'vakanssi' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Inline SVG for a Welcome finding row.
	 *
	 * @param string $name page | plug | link | shield.
	 * @return string Static, escape-free markup.
	 */
	private static function finding_icon( $name ) {
		$paths = array(
			'page'   => '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6"/>',
			'plug'   => '<path d="M12 22v-5"/><path d="M9 8V2M15 8V2"/><path d="M6 8h12v3a6 6 0 0 1-12 0z"/>',
			'link'   => '<path d="M10 13a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-1 1"/><path d="M14 11a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l1-1"/>',
			'shield' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
		);
		$path  = isset( $paths[ $name ] ) ? $paths[ $name ] : $paths['page'];

		return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false">' . $path . '</svg>';
	}

	/**
	 * Step 4: import from another hiring plugin (only rendered when source
	 * data was detected). Batches run through the same admin-post handler and
	 * loop on this step; JS auto-continues, without JS each batch is a click.
	 *
	 * @return void
	 */
	private function render_step_import() {
		$sources = $this->import_sources();
		if ( array() === $sources || ! class_exists( \Vakanssi\Modules\Import\ImportRunner::class ) ) {
			// Belt-and-braces: availability was checked upstream, but a
			// half-loaded module must degrade to the emails step, not fatal
			// inside a chrome-less takeover.
			$this->render_step_sender();
			return;
		}
		$runner = new \Vakanssi\Modules\Import\ImportRunner();
		// The redirect after a batch (handle(), step 4) carries an
		// IMPORT_CONTINUE_NONCE. Only with a valid one does this step mark the
		// source for setup.js to click the next batch. A link without it, or
		// with a forged one, shows the same progress and Continue import
		// button and waits for a click: otherwise anyone could send an admin a
		// link that runs an import batch in their browser.
		$batch_nonce    = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$batch_nonce_ok = wp_verify_nonce( $batch_nonce, self::IMPORT_CONTINUE_NONCE );
		$looping        = $batch_nonce_ok && isset( $_GET['importing'] ) ? sanitize_key( wp_unslash( $_GET['importing'] ) ) : '';
		// Display state either way: which fixed failure message to show.
		$failed = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';
		?>
		<h1><?php esc_html_e( 'Bring your existing hiring data', 'vakanssi' ); ?></h1>
		<p class="hp-lede"><?php esc_html_e( 'Jobs, and where the source supports it, candidates, applications, and CVs. The original data is never modified, and running an import twice never duplicates anything.', 'vakanssi' ); ?></p>
		<?php if ( '' !== $failed ) : ?>
			<div class="hp-panel" role="alert">
				<p>
					<?php
					if ( 'vakanssi_import_locked' === $failed ) {
						esc_html_e( 'Another import batch is already running, likely the Import screen in another tab. Wait a moment, then continue here or there; progress is shared.', 'vakanssi' );
					} elseif ( 'vakanssi_import_cleanup_running' === $failed ) {
						esc_html_e( 'Old CV files are being cleaned up. Try again in a minute.', 'vakanssi' );
					} else {
						esc_html_e( 'The last batch failed. Progress up to that point is saved. Try continuing, and check the log under Hiring → Tools → Import if it keeps failing.', 'vakanssi' );
					}
					?>
				</p>
			</div>
		<?php endif; ?>
		<?php $this->open_form( 4 ); ?>
			<?php
			// One primary per state. With a single source the import action IS
			// the primary (in the actions row); the source box only shows the
			// numbers. With several sources each box gets its own secondary
			// Import button and the primary is Continue.
			$single         = 1 === count( $sources );
			$primary        = __( 'Continue', 'vakanssi' );
			$run_import_key = '';
			$skip           = __( 'Skip importing', 'vakanssi' );
			$all_done       = true;
			foreach ( $sources as $source ) {
				$state    = $runner->state( $source['key'] );
				$finished = isset( $state['phase'] ) && 'done' === $state['phase'];
				$started  = array() !== $state;
				$all_done = $all_done && $finished;
				if ( $single && ! $finished ) {
					$primary = $started
						? __( 'Continue import', 'vakanssi' )
						/* translators: %s: source plugin name. */
						: sprintf( __( 'Import from %s', 'vakanssi' ), $source['label'] );
					$run_import_key = $source['key'];
					if ( $started ) {
						$skip = __( 'Skip the rest for now', 'vakanssi' );
					}
				}
				$jobs_total = $started ? (int) $state['jobs_total'] : (int) $source['jobs'];
				$apps_total = $started ? (int) $state['apps_total'] : (int) $source['applications'];
				$jobs_done  = $finished ? (int) $state['jobs_imported'] : ( $started ? (int) $state['jobs_done'] : 0 );
				$apps_done  = $finished ? (int) $state['apps_imported'] : ( $started ? (int) $state['apps_done'] : 0 );
				$total      = max( 1, $jobs_total + $apps_total );
				$percent    = $finished ? 100 : (int) floor( 100 * ( $jobs_done + $apps_done ) / $total );
				?>
				<div class="hp-source" <?php echo ( $looping === $source['key'] && ! $finished ) ? 'data-hp-autocontinue="' . esc_attr( $source['key'] ) . '"' : ''; ?>>
					<div class="hp-source-head">
						<span class="hp-source-mark" aria-hidden="true"><?php echo esc_html( self::source_initials( $source['label'] ) ); ?></span>
						<div>
							<span class="hp-source-name"><?php echo esc_html( $source['label'] ); ?></span>
							<span class="hp-source-sub">
								<?php
								if ( $finished ) {
									esc_html_e( 'Imported. You can now deactivate the old plugin; its data was left untouched.', 'vakanssi' );
								} elseif ( $started ) {
									esc_html_e( 'Importing…', 'vakanssi' );
								} else {
									esc_html_e( 'Found on this site', 'vakanssi' );
								}
								?>
							</span>
						</div>
					</div>
					<div class="hp-source-stats">
						<div class="hp-stat">
							<b><?php echo esc_html( $started ? sprintf( /* translators: 1: done count, 2: total count. */ _x( '%1$s / %2$s', 'progress: done of total', 'vakanssi' ), number_format_i18n( $jobs_done ), number_format_i18n( $jobs_total ) ) : number_format_i18n( $jobs_total ) ); ?></b>
							<span><?php echo esc_html( _n( 'job', 'jobs', $jobs_total, 'vakanssi' ) ); ?></span>
						</div>
						<div class="hp-stat">
							<b><?php echo esc_html( $started ? sprintf( /* translators: 1: done count, 2: total count. */ _x( '%1$s / %2$s', 'progress: done of total', 'vakanssi' ), number_format_i18n( $apps_done ), number_format_i18n( $apps_total ) ) : number_format_i18n( $apps_total ) ); ?></b>
							<span><?php echo esc_html( _n( 'application', 'applications', $apps_total, 'vakanssi' ) ); ?></span>
						</div>
					</div>
					<?php if ( $started ) : ?>
						<div class="hp-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo (int) $percent; ?>" aria-label="<?php esc_attr_e( 'Import progress', 'vakanssi' ); ?>"><i style="inline-size:<?php echo (int) $percent; ?>%"></i></div>
					<?php endif; ?>
					<?php if ( ! $single && ! $finished ) : ?>
						<p class="hp-source-action">
							<button type="submit" class="hp-btn-secondary" name="run_import" value="<?php echo esc_attr( $source['key'] ); ?>">
								<?php
								if ( $started ) {
									esc_html_e( 'Continue import', 'vakanssi' );
								} else {
									/* translators: %s: source plugin name. */
									printf( esc_html__( 'Import from %s', 'vakanssi' ), esc_html( $source['label'] ) );
								}
								?>
							</button>
						</p>
					<?php endif; ?>
				</div>
				<?php
			}
			?>
			<p class="hp-hint"><?php esc_html_e( 'Runs in batches; you can leave and come back, progress is saved after every batch. The full log is under Hiring → Tools → Import.', 'vakanssi' ); ?></p>
			<?php
			// Once every import finished, skipping makes no sense: the primary
			// is Continue and there is nothing to skip.
			$this->actions_row( $primary, 3, $all_done ? '' : $skip, 5, '' !== $run_import_key ? 'run_import' : '', $run_import_key );
			?>
		</form>
		<?php
	}

	/**
	 * Two-letter mark for an import source box ("Simple Job Board" → "SJ").
	 *
	 * A bracketed aside is not part of the name, so "HireZoot (formerly WP Job
	 * Openings)" reads "HI", never "H(".
	 *
	 * @param string $label Source label.
	 * @return string
	 */
	private static function source_initials( $label ) {
		$bare  = preg_replace( '/\s*\([^)]*\)/u', '', (string) $label );
		$words = preg_split( '/\s+/', trim( null === $bare ? (string) $label : $bare ) );
		$words = array_values(
			array_filter(
				(array) $words,
				static function ( $w ) {
					return '' !== $w && 'wp' !== strtolower( $w );
				}
			)
		);
		if ( array() === $words ) {
			return 'IM';
		}
		// mb_substr() is safe bare: WordPress polyfills it (wp-includes/compat.php).
		// mb_strtoupper() is not polyfilled, and mbstring is an optional
		// extension, so without it this screen would fatal.
		$first    = mb_substr( $words[0], 0, 1 );
		$second   = isset( $words[1] ) ? mb_substr( $words[1], 0, 1 ) : mb_substr( $words[0], 1, 1 );
		$initials = $first . $second;

		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $initials, 'UTF-8' ) : strtoupper( $initials );
	}

	/**
	 * Careers-page status panel: builder guidance when the embed still needs
	 * adding by hand, otherwise the render-verification verdict.
	 *
	 * Never fakes success: when the loopback can't run, it says so and hands
	 * the check to the user instead of showing a green tick; with no verdict
	 * cached it says the page has not been checked and offers the check.
	 *
	 * @param array{status: string, count: int} $verify The verdict render_step_done() resolved.
	 * @return void
	 */
	private function render_embed_pending_panel( array $verify ) {
		$careers = (int) vakanssi_option( self::CAREERS_OPTION, 0 );
		$rival   = $this->careers_rival_listing();
		$builder = $this->careers_embed_pending();

		// The rival case wins over the builder one: an Elementor page holding
		// `[jobs]` is both, and telling that user to paste our shortcode would
		// hand them exactly the two-boards-one-page outcome we just avoided.
		if ( '' !== $rival ) {
			?>
			<div class="hp-panel" role="status">
				<p class="hp-panel-title"><?php esc_html_e( 'One step left on your careers page', 'vakanssi' ); ?></p>
				<p>
					<?php
					printf(
						/* translators: %s: the other hiring plugin's name, e.g. WP Job Manager. */
						esc_html__( 'This page still lists jobs from %s, so we left it alone. Two job boards on one page would send applicants down two different paths.', 'vakanssi' ),
						esc_html( $rival )
					);
					?>
				</p>
				<p>
					<?php
					printf(
						/* translators: 1: opening link tag to the import tool, 2: closing link tag. */
						esc_html__( 'Bring those jobs across with %1$sImport%2$s, then edit the page: remove the old list and add Vakanssi\'s in its place.', 'vakanssi' ),
						'<a href="' . esc_url( admin_url( 'admin.php?page=' . Admin::MENU_SLUG . '-tools&tab=import' ) ) . '">',
						'</a>'
					);
					?>
				</p>
				<p>
					<a href="<?php echo esc_url( (string) get_edit_post_link( $careers ) ); ?>"><?php esc_html_e( 'Edit the page', 'vakanssi' ); ?></a>.
					<?php esc_html_e( 'Add the Job Listings block, or paste', 'vakanssi' ); ?> <code>[vakanssi_jobs]</code>.
				</p>
			</div>
			<?php
			return;
		}

		if ( '' !== $builder ) {
			?>
			<div class="hp-panel" role="status">
				<p class="hp-panel-title"><?php esc_html_e( 'One step left on your careers page', 'vakanssi' ); ?></p>
				<p>
					<?php
					printf(
						/* translators: %s: page builder name, e.g. Elementor. */
						esc_html__( 'Your careers page is built with %s, so we didn’t edit it. Open the page in your builder and add the jobs list yourself.', 'vakanssi' ),
						esc_html( $builder )
					);
					?>
				</p>
				<?php if ( 'Elementor' === $builder ) : ?>
					<p><?php esc_html_e( 'Vakanssi ships Elementor widgets: drag in the Jobs widget, or use a Shortcode element with:', 'vakanssi' ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'Add a shortcode element and paste:', 'vakanssi' ); ?></p>
				<?php endif; ?>
				<p><code>[vakanssi_jobs]</code></p>
				<p>
					<a href="<?php echo esc_url( (string) get_edit_post_link( $careers ) ); ?>"><?php esc_html_e( 'Edit the page', 'vakanssi' ); ?></a>.
					<?php esc_html_e( 'Your open roles will appear where you drop it.', 'vakanssi' ); ?>
				</p>
			</div>
			<?php
			return;
		}

		if ( 'none' === $verify['status'] ) {
			return;
		}

		if ( 'ok' === $verify['status'] ) {
			// The receipt row carries the "Verified" state; no second panel.
			return;
		}

		if ( 'unchecked' === $verify['status'] ) {
			?>
			<div class="hp-panel" role="status">
				<p class="hp-panel-title"><?php esc_html_e( 'Your careers page hasn’t been checked yet', 'vakanssi' ); ?></p>
				<p><?php esc_html_e( 'The check loads the page and confirms the jobs list appears on it.', 'vakanssi' ); ?></p>
				<p><a href="<?php echo esc_url( $this->recheck_url() ); ?>"><?php esc_html_e( 'Check it now', 'vakanssi' ); ?></a></p>
			</div>
			<?php
			return;
		}

		if ( 'missing' === $verify['status'] ) {
			?>
			<div class="hp-panel" role="status">
				<p class="hp-panel-title"><?php esc_html_e( 'Your careers page isn’t showing jobs yet', 'vakanssi' ); ?></p>
				<?php
				// Both likely causes, every time. Telling them apart from the
				// stored content was tried in 1.3.7 and dropped: other plugins'
				// blocks, patterns and shortcodes can bring the list in, so no
				// reading of the content says reliably that it is gone.
				?>
				<p><?php esc_html_e( 'We loaded the page and couldn’t find the jobs list in it. One of two things usually causes this:', 'vakanssi' ); ?></p>
				<ul>
					<li>
						<?php
						printf(
							/* translators: %s: the jobs shortcode, [vakanssi_jobs]. */
							esc_html__( 'The jobs list was taken off the page. Edit the page and add the Job Listings block, or paste %s.', 'vakanssi' ),
							'<code>[vakanssi_jobs]</code>'
						);
						?>
					</li>
					<li>
						<?php
						printf(
							/* translators: %s: the jobs shortcode, [vakanssi_jobs]. */
							esc_html__( 'The page’s template doesn’t print the page content, which is common with custom “canvas” templates. Choose another template, or paste %s where the page builds its content.', 'vakanssi' ),
							'<code>[vakanssi_jobs]</code>'
						);
						?>
					</li>
				</ul>
				<p>
					<a href="<?php echo esc_url( (string) get_edit_post_link( $careers ) ); ?>"><?php esc_html_e( 'Edit the page', 'vakanssi' ); ?></a>
					&nbsp;·&nbsp;
					<a href="<?php echo esc_url( $this->recheck_url() ); ?>"><?php esc_html_e( 'Check again', 'vakanssi' ); ?></a>
				</p>
			</div>
			<?php
			return;
		}

		// Unreachable: hand the check to the user, honestly.
		?>
		<div class="hp-panel" role="status">
			<p class="hp-panel-title"><?php esc_html_e( 'We couldn’t check your careers page automatically', 'vakanssi' ); ?></p>
			<p><?php esc_html_e( 'Your site didn’t answer our request (some hosts block loopback requests; it doesn’t mean the page is broken). Open the page and confirm the jobs list appears.', 'vakanssi' ); ?></p>
			<p>
				<a href="<?php echo esc_url( (string) get_permalink( $careers ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open the page', 'vakanssi' ); ?></a>
				&nbsp;·&nbsp;
				<a href="<?php echo esc_url( $this->recheck_url() ); ?>"><?php esc_html_e( 'Try the check again', 'vakanssi' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * The done step's check link: the only GET that runs the careers-page
	 * check, so it carries a RECHECK_NONCE that render_step_done() verifies.
	 *
	 * @return string
	 */
	private function recheck_url() {
		return wp_nonce_url( add_query_arg( 'recheck', '1', $this->step_url( self::STEPS ) ), self::RECHECK_NONCE );
	}

	/**
	 * Step 5: completion (GET-only, no form).
	 *
	 * @return void
	 */
	/**
	 * The URL that actually lists jobs on this site right now, or '' when
	 * nothing does yet.
	 *
	 * The wizard used to print `home_url( '/' . $base . '/' )` on two screens
	 * and describe it as where jobs always live. It is not, in either of the
	 * two situations a first-time site owner is most likely to be in:
	 *
	 *   - On a brand-new WordPress.org install, permalinks are Plain. Pretty
	 *     paths are not routed at all, so `/jobs/` quietly serves the HOME PAGE
	 *     with a 200 — which is worse than a 404, because it looks like the
	 *     wizard worked.
	 *   - After the wizard creates a careers page it turns the archive OFF, so
	 *     that same `/jobs/` becomes a genuine 404 on the very screen that had
	 *     just advertised it.
	 *
	 * So resolve it instead of asserting it: the careers page when one is
	 * connected, otherwise the archive link WordPress itself generates (which
	 * is the `?post_type=` query form on Plain permalinks), and '' when the
	 * archive is off with no page — a state the caller has to describe rather
	 * than link to.
	 *
	 * @return string
	 */
	public function jobs_listing_url() {
		$page_id = (int) vakanssi_option( self::CAREERS_OPTION, 0 );
		if ( $page_id > 0 && 'publish' === get_post_status( $page_id ) ) {
			return (string) get_permalink( $page_id );
		}

		if ( ! empty( vakanssi_setting( 'disable_archive', false ) ) ) {
			return '';
		}

		return (string) get_post_type_archive_link( JobPostType::POST_TYPE );
	}

	/**
	 * Whether this site is still on Plain permalinks, where none of the pretty
	 * job URLs the wizard talks about can resolve.
	 *
	 * @return bool
	 */
	public function plain_permalinks() {
		return '' === (string) get_option( 'permalink_structure', '' );
	}

	/**
	 * Permalink of the most recent published job, or '' when none exist yet.
	 *
	 * Powers the done step's "View a sample job" link, so a site owner can see a
	 * real single job page — rendered by {@see \Vakanssi\Modules\Jobs\SingleJobTemplate}
	 * — before they leave setup. Public so it is unit-testable.
	 *
	 * With no published job yet, the newest sample job stands in: sample jobs
	 * are never published (SampleJobs), but the wizard is run by staff, who
	 * get the labelled preview of the page, which is the point of the link.
	 *
	 * @return string
	 */
	public function latest_published_job_url() {
		foreach ( array( 'publish', SampleJobs::STATUS ) as $status ) {
			$ids = get_posts(
				array(
					'post_type'        => JobPostType::POST_TYPE,
					'post_status'      => $status,
					'numberposts'      => 1,
					'orderby'          => 'date',
					'order'            => 'DESC',
					'fields'           => 'ids',
					'suppress_filters' => false,
					'no_found_rows'    => true,
				)
			);
			if ( ! empty( $ids ) ) {
				return (string) get_permalink( (int) $ids[0] );
			}
		}

		return '';
	}

	/**
	 * The Careers page row's reachability line: whether the home page links
	 * to the careers page, as MEASURED by {@see CareersPageReach::measure()},
	 * plus the one action that fixes it when it does not.
	 *
	 * Never asserts "not linked" without a measurement: with no cached result,
	 * or when the home page could not be loaded, the line says exactly that
	 * and how to link the page. The add button appears only once the home page
	 * was measured as not linking the page, only for a classic menu on a
	 * header location, and only to a user who may edit menus. It is a form of
	 * its own (the receipt sits outside the step form).
	 *
	 * Both results are kept until one of the saves
	 * {@see CareersPageReach::register_invalidation()} lists clears them, so
	 * when both were measured the row ends with when (the older of the two
	 * times), and a "Check again" link when the row has no other. With either
	 * one not measured, the screen already says so and the row shows no time.
	 *
	 * @param int                  $careers Careers page id.
	 * @param array<string, mixed> $verify  The careers-page verdict the row shows.
	 * @return void
	 */
	private function render_careers_reach( $careers, array $verify ) {
		$reach     = CareersPageReach::check( $careers );
		$can_menus = current_user_can( 'edit_theme_options' );
		$classic   = ! ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() );
		$link      = static function ( $url, $text ) {
			return '<a href="' . esc_url( $url ) . '">' . esc_html( $text ) . '</a>';
		};
		$menus     = $link( admin_url( 'nav-menus.php' ), __( 'Appearance → Menus', 'vakanssi' ) );
		// The 6.6 address; newer WordPress redirects it to the Navigation screen.
		$editor = $link( admin_url( 'site-editor.php?path=%2Fnavigation' ), __( 'Appearance → Editor → Navigation', 'vakanssi' ) );
		if ( ! $can_menus ) {
			$howto = esc_html__( 'Ask a site administrator to link it from your site’s navigation.', 'vakanssi' );
		} elseif ( $classic ) {
			/* translators: %s: link to Appearance > Menus. */
			$howto = sprintf( esc_html__( 'To link it, add it to a menu under %s.', 'vakanssi' ), $menus );
		} else {
			/* translators: %s: link to the Site Editor's Navigation screen. */
			$howto = sprintf( esc_html__( 'To link it, add it under %s.', 'vakanssi' ), $editor );
		}
		$button = false;

		switch ( $reach['state'] ) {
			case CareersPageReach::LINKED:
				$line = 'front' === $reach['via']
					? esc_html__( 'It is your home page, so every visitor lands on it.', 'vakanssi' )
					: esc_html__( 'Visitors can reach it from your home page.', 'vakanssi' );
				break;
			case CareersPageReach::UNLINKED:
				$line = esc_html__( 'Your home page doesn’t link to it yet.', 'vakanssi' );
				if ( $reach['menu_id'] > 0 && $reach['in_menu'] ) {
					/* translators: %s: name of the site's menu. */
					$line .= ' ' . sprintf( esc_html__( 'It is in your “%s” menu, but the home page doesn’t show that menu.', 'vakanssi' ), esc_html( $reach['menu_name'] ) ) . ' ' . (
						$can_menus
							/* translators: %s: link to Appearance > Menus. */
							? sprintf( esc_html__( 'Check where that menu appears under %s.', 'vakanssi' ), $menus )
							: $howto
					);
				} elseif ( $reach['menu_id'] > 0 && $can_menus ) {
					$button = true;
				} else {
					$line .= ' ' . $howto;
				}
				break;
			case CareersPageReach::UNREACHABLE:
				$line = esc_html__( 'We couldn’t load your home page to check whether it links to it.', 'vakanssi' )
					. ' ' . $link( $this->recheck_url(), __( 'Try again', 'vakanssi' ) ) . '. ' . $howto;
				break;
			case CareersPageReach::UNCHECKED:
				$line = esc_html__( 'We haven’t checked whether your home page links to it yet.', 'vakanssi' )
					. ' ' . $link( $this->recheck_url(), __( 'Check now', 'vakanssi' ) ) . '. ' . $howto;
				break;
			default:
				return;
		}

		// The add-to-menu handler's failure redirect carries its own nonce, so
		// a crafted link cannot make this screen claim a failed add.
		$menu_nonce  = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$menu_valid  = wp_verify_nonce( $menu_nonce, self::MENU_FAILED_NONCE );
		$menu_failed = $menu_valid && isset( $_GET['menu'] ) && 'failed' === sanitize_key( wp_unslash( $_GET['menu'] ) );
		if ( $menu_failed && CareersPageReach::LINKED !== $reach['state'] ) {
			/* translators: %s: link to Appearance > Menus. */
			$line   = sprintf( esc_html__( 'We couldn’t add it to your menu. Add it under %s.', 'vakanssi' ), $menus );
			$button = false;
		}

		printf(
			'<span class="hp-ledger-sub hp-reach" data-hp-reach="%1$s">%2$s</span>',
			esc_attr( $reach['state'] ),
			wp_kses( $line, array( 'a' => array( 'href' => true ) ) )
		);

		// Every result the row shows must be a measured one with its time;
		// "It is your home page" is read live, not measured.
		$times = array( isset( $verify['checked'] ) ? (int) $verify['checked'] : 0 );
		if ( 'front' !== $reach['via'] ) {
			$times[] = (int) $reach['checked'];
		}
		if ( 0 < min( $times ) ) {
			/* translators: %s: date and time the checks ran. */
			$checked = sprintf( esc_html__( 'Last checked %s.', 'vakanssi' ), esc_html( wp_date( vakanssi_datetime_format(), min( $times ) ) ) );
			if ( CareersPageReach::UNREACHABLE !== $reach['state'] ) { // That line has its own "Try again".
				$checked .= ' ' . $link( $this->recheck_url(), __( 'Check again', 'vakanssi' ) );
			}
			printf(
				'<span class="hp-ledger-sub hp-checked">%s</span>',
				wp_kses( $checked, array( 'a' => array( 'href' => true ) ) )
			);
		}

		if ( $button ) {
			?>
			<form class="hp-reach-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::MENU_ACTION ); ?>" />
				<?php wp_nonce_field( self::MENU_ACTION ); ?>
				<button type="submit" class="hp-btn-secondary hp-btn-secondary--sm">
					<?php
					/* translators: %s: name of the site's navigation menu. */
					printf( esc_html__( 'Add to “%s” menu', 'vakanssi' ), esc_html( $reach['menu_name'] ) );
					?>
				</button>
			</form>
			<?php
		}
	}

	/**
	 * Render the final "you're all set" receipt step.
	 *
	 * @return void
	 */
	private function render_step_done() {
		$careers    = (int) vakanssi_option( self::CAREERS_OPTION, 0 );
		$has_page   = $careers > 0 && 'publish' === get_post_status( $careers );
		$sample_job = $this->latest_published_job_url();
		$sampled    = ( new SampleContent() )->exists();
		$company    = (string) vakanssi_setting( 'company_name', '' );
		$emails     = (array) get_option( EmailTemplates::OPTION, array() );
		$imported   = $this->finished_imports();
		$onboarded  = (bool) vakanssi_option( 'onboarded' );
		$listing    = $has_page ? '' : $this->jobs_listing_url();
		$storage    = vakanssi()->get( 'storage' );
		// One answer for the headline and the receipt row below, the same one
		// the storage notice shows on the other screens (it does not render
		// on this one).
		$storage_state = StorageNotice::state( $storage );
		?>
		<?php if ( $onboarded ) : ?>
			<svg class="hp-done-mark" viewBox="0 0 43 48" aria-hidden="true" focusable="false"><circle fill="#f59e0b" cx="21.4" cy="8.1" r="8.1"/><path fill="none" stroke="#0d9488" stroke-linecap="round" stroke-linejoin="round" stroke-width="10.3" d="M5.1 24.4l16.2 18.4 16.2-18.4"/></svg>
			<h1>
				<?php
				if ( StorageNotice::STATE_LIVE_EXPOSED === $storage_state ) {
					esc_html_e( 'Setup is almost done. Fix one server setting now: candidate files are not protected.', 'vakanssi' );
				} elseif ( StorageNotice::STATE_LIVE_UNVERIFIED === $storage_state ) {
					esc_html_e( 'Setup is almost done. Fix one server setting now: candidate files are not confirmed protected.', 'vakanssi' );
				} elseif ( StorageNotice::STATE_INVALID === $storage_state ) {
					esc_html_e( 'Setup is almost done. Candidate files cannot be stored yet: fix the storage folder setting.', 'vakanssi' );
				} elseif ( StorageNotice::STATE_PROTECTED !== $storage_state ) {
					esc_html_e( 'Setup is almost done. One server setting is left before you take applications.', 'vakanssi' );
				} elseif ( '' !== $company ) {
					/* translators: %s: company name. */
					printf( esc_html__( 'Setup is done. %s can take applications.', 'vakanssi' ), esc_html( $company ) );
				} else {
					esc_html_e( 'Setup is done. You can take applications.', 'vakanssi' );
				}
				?>
			</h1>
			<p class="hp-lede"><?php esc_html_e( 'Here is what this setup did, with a link to change each item.', 'vakanssi' ); ?></p>
		<?php else : ?>
			<?php // Deep-linked before the Emails step posted: do not congratulate over an empty receipt. ?>
			<h1><?php esc_html_e( 'Setup isn’t finished yet', 'vakanssi' ); ?></h1>
			<p class="hp-lede">
				<?php
				printf(
					/* translators: %s: link to the first setup step. */
					esc_html__( 'The steps below are still open. %s to finish in about two minutes.', 'vakanssi' ),
					'<a href="' . esc_url( $this->step_url( '' === $company ? 2 : ( $has_page ? 5 : 3 ) ) ) . '">' . esc_html__( 'Pick up where you left off', 'vakanssi' ) . '</a>'
				);
				?>
			</p>
		<?php endif; ?>
		<?php
		// The receipt is a ledger: label column, value column, one action column.
		// A value never shares a line with its action, sub-facts belong to the
		// value, and addresses use the same pill as the Careers step.
		//
		// The careers-page check is a loopback request plus a cached verdict,
		// so a plain GET of this step never runs it: it shows the verdict the
		// final POST cached just before redirecting here (redirect_to_step()),
		// or "not checked yet". Only the step's own check link, which carries
		// a RECHECK_NONCE, runs the check from here.
		$recheck_nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$recheck_valid = wp_verify_nonce( $recheck_nonce, self::RECHECK_NONCE );
		$recheck       = isset( $_GET['recheck'] ) && $recheck_valid;
		if ( ! $has_page ) {
			$verify = array(
				'status' => 'none',
				'count'  => 0,
			);
		} elseif ( $recheck ) {
			$verify = $this->verify_careers_page( true );
			CareersPageReach::measure( $careers, true, ! empty( $verify['transport'] ) );
		} else {
			$verify = $this->careers_verdict();
		}
		// "Uses /careers/ because another plugin uses /jobs/": read from what is
		// true now (a foreign post type or taxonomy on the default base), not
		// from the activation transient, which complete() has cleared.
		$moved_base = PermalinkBase::DEFAULT_BASE !== PermalinkBase::base()
			&& array() !== PermalinkBase::conflicts( PermalinkBase::DEFAULT_BASE, false );
		$rows       = array();

		if ( '' !== $company ) {
			$rows[] = array(
				'label'  => __( 'Company', 'vakanssi' ),
				'value'  => '<span class="hp-ledger-val">' . esc_html( $company ) . '</span>',
				'link'   => admin_url( 'admin.php?page=' . Admin::MENU_SLUG . '-settings' ),
				'action' => __( 'Change', 'vakanssi' ),
			);
		}

		if ( $has_page ) {
			$value = '<span class="hp-url">' . $this->url_pill( (string) get_permalink( $careers ), '' ) . '</span>';
			$sub   = '';
			if ( 'ok' === $verify['status'] ) {
				// No count: the verdict is kept until a listed save clears it,
				// and the number of open roles changes with every job published.
				$value .= '<span class="hp-pill-ok">' . esc_html__( 'Verified', 'vakanssi' ) . '</span>';
				$sub    = esc_html__( 'The jobs list renders and fills in as you publish roles.', 'vakanssi' );
			}
			$rows[] = array(
				'label'  => __( 'Careers page', 'vakanssi' ),
				'value'  => $value . ( '' !== $sub ? '<span class="hp-ledger-sub">' . $sub . '</span>' : '' ),
				'link'   => (string) get_permalink( $careers ),
				'action' => __( 'View', 'vakanssi' ),
				'blank'  => true,
				'reach'  => true,
			);
		} else {
			$value = '<span class="hp-ledger-val">' . esc_html__( 'None yet', 'vakanssi' ) . '</span>';
			$sub   = '' !== $listing
				? sprintf(
					/* translators: %s: address of the built-in jobs listing. */
					esc_html__( 'Jobs are listed at %s (built in).', 'vakanssi' ),
					'<a href="' . esc_url( $listing ) . '" target="_blank" rel="noopener">' . esc_html( $this->url_display_path( $listing ) ) . '</a>'
				)
				: esc_html__( 'The built-in listing is off too, so nothing lists your jobs.', 'vakanssi' );
			$rows[] = array(
				'label'  => __( 'Careers page', 'vakanssi' ),
				'value'  => $value . '<span class="hp-ledger-sub">' . $sub . '</span>',
				'link'   => $this->step_url( 3 ),
				'action' => __( 'Set one up', 'vakanssi' ),
			);
		}

		$job_addresses = $this->resulting_addresses( 'skip' );
		// A block theme on WordPress < 6.7 cannot get the branded job template
		// (LegacyBlockThemeArchive explains why), so do not promise it there.
		// An owner who chose "My theme's template" gets that template on every
		// version, so neither the branded promise nor the update advice applies.
		$theme_layout = 'vakanssi' !== vakanssi_setting( 'single_template', 'vakanssi' );
		$unbranded    = ! $theme_layout
			&& (bool) call_user_func( array( $this->legacy_archive, 'job_pages_unbranded' ) );
		if ( $theme_layout ) {
			$sub = esc_html__( 'Shown with your theme\'s template, as set in Page layout.', 'vakanssi' );
		} elseif ( $unbranded ) {
			$sub = esc_html__( 'Shown in your theme\'s post layout. Update WordPress to 6.7 or later to get the branded layout.', 'vakanssi' );
		} else {
			$sub = esc_html__( 'Branded layout, no theme setup needed.', 'vakanssi' );
		}
		if ( $moved_base ) {
			if ( $theme_layout ) {
				/* translators: 1: job URL base in use, 2: the default base another plugin claimed. */
				$format = esc_html__( 'Uses /%1$s/ because another plugin uses /%2$s/. Shown with your theme\'s template, as set in Page layout.', 'vakanssi' );
			} elseif ( $unbranded ) {
				/* translators: 1: job URL base in use, 2: the default base another plugin claimed. */
				$format = esc_html__( 'Uses /%1$s/ because another plugin uses /%2$s/. Shown in your theme\'s post layout. Update WordPress to 6.7 or later to get the branded layout.', 'vakanssi' );
			} else {
				/* translators: 1: job URL base in use, 2: the default base another plugin claimed. */
				$format = esc_html__( 'Uses /%1$s/ because another plugin uses /%2$s/. Branded layout, no theme setup needed.', 'vakanssi' );
			}
			$sub = sprintf( $format, esc_html( PermalinkBase::base() ), esc_html( PermalinkBase::DEFAULT_BASE ) );
		}
		$rows[] = array(
			'label'  => __( 'Job pages', 'vakanssi' ),
			'value'  => '<span class="hp-url">' . $this->url_pill( $job_addresses['job'], 'job-title' ) . '</span><span class="hp-ledger-sub">' . $sub . '</span>',
			'link'   => '' !== $sample_job ? $sample_job : admin_url( 'admin.php?page=' . Admin::MENU_SLUG . '-settings&tab=jobs#card-job-urls' ),
			'action' => '' !== $sample_job ? __( 'View', 'vakanssi' ) : __( 'Change', 'vakanssi' ),
			'blank'  => '' !== $sample_job,
		);

		// The Getting-started item of the same name, in the same state
		// ({@see StorageNotice::state()}): the receipt is the one place the
		// wizard shows setup status, and the storage notice does not render on
		// this screen. The import step can store CVs and publish jobs, so the
		// live states are reachable here.
		if ( StorageNotice::STATE_INVALID === $storage_state ) {
			$rows[] = array(
				'label'  => __( 'Protect candidate files', 'vakanssi' ),
				'value'  => '<span class="hp-ledger-val">' . esc_html__( 'Vakanssi cannot store candidate files', 'vakanssi' ) . '</span><span class="hp-ledger-sub">' . esc_html( $storage->invalid_location_message() ) . '</span>',
				'link'   => StorageNotice::status_url(),
				'action' => __( 'Fix it', 'vakanssi' ),
			);
		} elseif ( StorageNotice::STATE_PROTECTED === $storage_state ) {
			$rows[] = array(
				'label'  => __( 'Protect candidate files', 'vakanssi' ),
				'value'  => '<span class="hp-ledger-val">' . esc_html__( 'Done', 'vakanssi' ) . '</span><span class="hp-ledger-sub">' . esc_html__( 'CVs cannot be downloaded directly from your server.', 'vakanssi' ) . '</span>',
				'link'   => StorageNotice::status_url(),
				'action' => __( 'View', 'vakanssi' ),
			);
		} elseif ( StorageNotice::STATE_LIVE_EXPOSED === $storage_state ) {
			$rows[] = array(
				'label'  => __( 'Protect candidate files', 'vakanssi' ),
				'value'  => '<span class="hp-ledger-val">' . esc_html__( 'CVs can be downloaded directly right now', 'vakanssi' ) . '</span><span class="hp-ledger-sub">' . esc_html__( 'Add the server rule now: this site takes applications or already holds CVs.', 'vakanssi' ) . '</span>',
				'link'   => StorageNotice::status_url(),
				'action' => __( 'Fix it', 'vakanssi' ),
			);
		} elseif ( StorageNotice::STATE_LIVE_UNVERIFIED === $storage_state ) {
			$rows[] = array(
				'label'  => __( 'Protect candidate files', 'vakanssi' ),
				'value'  => '<span class="hp-ledger-val">' . esc_html__( 'Not confirmed protected', 'vakanssi' ) . '</span><span class="hp-ledger-sub">' . esc_html__( 'Vakanssi could not confirm that CVs are blocked from direct download. Add the server rule, then check again.', 'vakanssi' ) . '</span>',
				'link'   => StorageNotice::status_url(),
				'action' => __( 'Fix it', 'vakanssi' ),
			);
		} else {
			$rows[] = array(
				'label'  => __( 'Protect candidate files', 'vakanssi' ),
				'value'  => '<span class="hp-ledger-val">' . esc_html__( 'One server setting to finish', 'vakanssi' ) . '</span><span class="hp-ledger-sub">' . esc_html__( 'Add a server rule before your first job takes applications, so CVs cannot be downloaded directly.', 'vakanssi' ) . '</span>',
				'link'   => StorageNotice::status_url(),
				'action' => __( 'Fix it', 'vakanssi' ),
			);
		}

		foreach ( $imported as $line ) {
			$rows[] = array(
				'label'  => __( 'Imported', 'vakanssi' ),
				'value'  => '<span class="hp-ledger-val">' . esc_html( $line ) . '</span>',
				'link'   => admin_url( 'admin.php?page=' . Admin::MENU_SLUG . '-tools&tab=import' ),
				'action' => __( 'View', 'vakanssi' ),
			);
		}

		if ( ! empty( $emails['notify_email'] ) ) {
			$rows[] = array(
				'label'  => __( 'Notifications', 'vakanssi' ),
				'value'  => '<span class="hp-ledger-val">' . esc_html( (string) $emails['notify_email'] ) . '</span>',
				'link'   => admin_url( 'admin.php?page=' . Admin::MENU_SLUG . '-settings&tab=emails' ),
				'action' => __( 'Change', 'vakanssi' ),
			);
		}

		if ( $sampled ) {
			$rows[] = array(
				'label'  => __( 'Sample data', 'vakanssi' ),
				'value'  => '<span class="hp-ledger-val">' . esc_html__( 'Installed', 'vakanssi' ) . '</span><span class="hp-ledger-sub">' . esc_html__( 'Example jobs and candidates, hidden from visitors. Remove them in one click.', 'vakanssi' ) . '</span>',
				'link'   => admin_url( 'admin.php?page=' . Admin::MENU_SLUG . '-tools&tab=status' ),
				'action' => __( 'Remove', 'vakanssi' ),
			);
		}
		?>
		<div class="hp-panel">
			<p class="hp-panel-title"><?php esc_html_e( 'Receipt', 'vakanssi' ); ?></p>
			<dl class="hp-ledger">
				<?php foreach ( $rows as $row ) : ?>
					<dt class="hp-ledger-k"><?php echo esc_html( $row['label'] ); ?></dt>
					<dd class="hp-ledger-v">
						<?php
						echo wp_kses_post( $row['value'] );
						if ( ! empty( $row['reach'] ) ) {
							$this->render_careers_reach( $careers, $verify );
						}
						?>
					</dd>
					<dd class="hp-ledger-a"><a href="<?php echo esc_url( $row['link'] ); ?>"<?php echo ! empty( $row['blank'] ) ? ' target="_blank" rel="noopener"' : ''; ?>><?php echo esc_html( $row['action'] ); ?></a></dd>
				<?php endforeach; ?>
			</dl>
		</div>
		<?php $this->render_embed_pending_panel( $verify ); ?>
		<?php
		$show_sample = ! $sampled && array() === $imported;
		$show_import = array() === $imported && $this->import_step_available();
		?>
		<h2 class="hp-next-heading"><?php esc_html_e( 'Start hiring', 'vakanssi' ); ?></h2>
		<?php $this->open_form( 6 ); ?>
			<?php
			// One fork, one primary: post the first job (the dashboard checklist's
			// own next item, and the only thing that makes the product real). The
			// secondary is the fastest route to "I see how this works". Hiring HQ
			// stays a quiet link; an empty pipeline board is not offered.
			?>
			<div class="hp-fork<?php echo $show_sample ? '' : ' hp-fork--single'; ?>">
				<div class="hp-fork-card is-primary">
					<span class="hp-fork-title"><?php esc_html_e( 'Post your first job', 'vakanssi' ); ?></span>
					<span class="hp-fork-desc"><?php esc_html_e( 'Title, location, salary and the application form are ready. Google for Jobs data comes free.', 'vakanssi' ); ?></span>
					<a class="hp-btn-primary" href="<?php echo esc_url( admin_url( 'post-new.php?post_type=' . JobPostType::POST_TYPE ) ); ?>"><?php esc_html_e( 'Post a job', 'vakanssi' ); ?></a>
				</div>
				<?php if ( $show_sample ) : ?>
					<div class="hp-fork-card">
						<span class="hp-fork-title"><?php esc_html_e( 'Explore with sample data', 'vakanssi' ); ?></span>
						<span class="hp-fork-desc"><?php esc_html_e( '3 example jobs and 7 candidates across your pipeline, hidden from visitors and removable in one click.', 'vakanssi' ); ?></span>
						<button type="submit" class="hp-btn-secondary hp-btn-secondary--sm" name="install_sample" value="1"><?php esc_html_e( 'Add sample data', 'vakanssi' ); ?></button>
					</div>
				<?php endif; ?>
			</div>
		</form>
		<p class="hp-quiet">
			<?php
			if ( $show_import ) {
				$skipped = array();
				foreach ( $this->import_sources() as $source ) {
					$skipped[] = sprintf(
						/* translators: 1: jobs count, 2: source plugin name. */
						_n( '%1$s job from %2$s', '%1$s jobs from %2$s', (int) $source['jobs'], 'vakanssi' ),
						number_format_i18n( (int) $source['jobs'] ),
						$source['label']
					);
				}
				printf(
					/* translators: 1: what was skipped, e.g. "2 jobs from Simple Job Board", 2: opening link to Tools › Import, 3: closing link. */
					esc_html__( 'You skipped importing %1$s; find them under %2$sTools → Import%3$s any time.', 'vakanssi' ),
					esc_html( implode( ', ', $skipped ) ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=' . Admin::MENU_SLUG . '-tools&tab=import' ) ) . '">',
					'</a>'
				);
				echo '<br>';
			}
			printf(
				/* translators: 1: opening link to Hiring HQ, 2: closing link. */
				esc_html__( 'Or %1$sgo to Hiring HQ%2$s.', 'vakanssi' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=' . Admin::MENU_SLUG . '&vakanssi_welcome=1' ) ) . '">',
				'</a>'
			);
			?>
		</p>
		<?php
	}
}
