<?php
/**
 * Loopback probes that exercise the plugin's real public surfaces.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Admin;

use Vakanssi\Modules\Intake\Spam\AntispamSettings;
use Vakanssi\Modules\Intake\Spam\SpamProviderResolver;
use Vakanssi\Modules\Intake\SpamGuard;
use Vakanssi\Modules\Jobs\JobPostType;
use Vakanssi\Support\ThemeShell;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs self-diagnostic HTTP probes: apply-form POST, REST GET, and the two
 * candidate-facing pages the active theme can break.
 */
final class CompatibilityProbe {

	/**
	 * The gates a real application passes AFTER the point this probe stops.
	 *
	 * {@see \Vakanssi\Modules\Intake\SubmissionHandler::handle()} short-circuits
	 * on a signed synthetic marker at the very top, so the loopback POST proves
	 * the transport and nothing past it. That is the right scope for finding
	 * firewalls, caches and loopback failures, and it is why this probe once
	 * reported "Application form: Working" while a Turnstile site key scoped to
	 * the wrong hostname was refusing every real application with a challenge
	 * the applicant could not even see.
	 *
	 * Keyed by a slug taken from the gate's own refusal in the handler, valued
	 * with what actually covers it. `CompatibilityProbeGateContractTest` derives
	 * the same set from the handler's source and fails when the two disagree, so
	 * a new gate cannot be added without someone deciding which check sees it.
	 *
	 * @var array<string, string>
	 */
	const UNPROBED_APPLY_GATES = array(
		'attempt_flood'  => 'Per-IP attempt throttle. Deliberately unprobed: tripping it would spend a real applicant\'s quota.',
		'burst'          => 'Site-wide burst backstop. Same reason as the attempt throttle.',
		'nonce'          => 'Nonce/session gate. Anonymous submitters fall through it by design; a probe cannot fail it meaningfully.',
		'spam_check'     => 'Honeypot, signed time-trap and the challenge provider. The challenge half is covered by challenge_probe(); the honeypot and time-trap are covered by the unit and integration suites, which can drive them deterministically.',
		'job_closed'     => 'Job open/closed gate. Covered by the integration suite.',
		'field_errors'   => 'The built-in field checks, reported together in one round trip: name and email, phone, consent, CV present and single, and CV type/size/signature without the extension veto. Covered by the integration suite (ApplyFormSweep139Test, OverLongFieldQuotaTest, ApplyFieldLengthTest, ApplyNonceAdvisoryTest), and by the storage check this probe already makes.',
		'extra_validate' => 'The vakanssi/intake/validate seam, run once the built-in checks pass. Owned by whatever hooks it; a malformed result is a rejection (ApplyFormSweep139Test).',
		'field_length'   => 'Field lengths on the filtered data (after vakanssi/intake/data, as in 1.3.8), including a source a filter made too long. Covered by the integration suite (PhoneOrSourceOver64CharactersTest, ApplyFieldLengthTest).',
		'cv_valid'       => 'The CV through every check including the vakanssi/storage/validate_file veto. Covered by the integration suite, and by the storage check this probe already makes.',
		'rate_limit'     => 'Per-IP submission rate limit. Deliberately unprobed, as above.',
		'capture'        => 'Persistence. Covered by the integration suite and by the storage check this probe already makes.',
	);

	/**
	 * Run all probes.
	 *
	 * @return array{apply:array,rest:array,careers:array,challenge:array}
	 */
	public function run() {
		return array(
			'apply'     => $this->qualify_apply( $this->apply_probe() ),
			'rest'      => $this->rest_probe(),
			'careers'   => $this->careers_probe(),
			'challenge' => $this->challenge_probe(),
		);
	}

	/**
	 * Stop a passing apply row from claiming more than it measured.
	 *
	 * The loopback POST skips the challenge, so on a site that runs one, a bare
	 * "Working." is the sentence that misleads. Downgraded to its own status
	 * whose copy says what was left out and points at the row that covers it.
	 * Only a PASS is rewritten: a real failure keeps its own, more urgent,
	 * verdict.
	 *
	 * @param array{status:string,detail:string} $row Result from {@see self::apply_probe()}.
	 * @return array{status:string,detail:string}
	 */
	public function qualify_apply( array $row ) {
		if ( 'pass' !== ( isset( $row['status'] ) ? $row['status'] : '' ) ) {
			return $row;
		}

		$provider = ( new SpamProviderResolver() )->active();
		if ( null === $provider ) {
			return $row;
		}
		$id = SpamProviderResolver::safe_call( $provider, 'id', array(), 'string' );
		if ( $id['ok'] && 'none' === $id['value'] ) {
			return $row;
		}

		$row['status'] = 'pass_no_challenge';

		return $row;
	}

	/**
	 * Whether the configured anti-spam challenge is actually known to work.
	 *
	 * This one cannot be probed over loopback: obtaining a challenge token needs
	 * a real browser running the provider's widget, which is exactly why the
	 * settings screen has a "Test these keys" button. So this reports the verdict
	 * that button recorded, through {@see AntispamSettings::status_line()} — the
	 * single owner of that sentence — rather than writing a second copy of it
	 * that could drift from the settings screen.
	 *
	 * @return array{status:string,detail:string}
	 */
	public function challenge_probe() {
		$provider = ( new SpamProviderResolver() )->active();
		$id       = null === $provider ? array(
			'ok'    => true,
			'value' => 'none',
		) : SpamProviderResolver::safe_call( $provider, 'id', array(), 'string' );

		if ( $id['ok'] && 'none' === $id['value'] ) {
			return array(
				'status' => 'skipped',
				'detail' => __( 'No anti-spam challenge is switched on.', 'vakanssi' ),
			);
		}

		if ( $id['ok'] && '' === $id['value'] ) {
			SpamProviderResolver::log_provider_fault( $provider, 'id', 'answered nothing' );
		}
		if ( ! $id['ok'] || '' === $id['value'] ) {
			// Switched on, but the provider cannot say what it is. The apply
			// form refuses applicants over this on a fail-closed site, so it is
			// the opposite of "no challenge".
			return array(
				'status' => 'challenge_unverified',
				'detail' => __( 'The anti-spam challenge is switched on, but the provider did not answer. The PHP error log has the cause.', 'vakanssi' ),
			);
		}

		$configured = SpamProviderResolver::safe_call( $provider, 'is_configured', array(), 'bool' );
		$state      = AntispamSettings::status_line(
			(string) $id['value'],
			$configured['ok'] && true === $configured['value'],
			true
		);

		if ( 'is-ok' === $state['class'] ) {
			return array(
				'status' => 'pass',
				'detail' => $state['text'],
			);
		}

		return array(
			'status' => 'challenge_unverified',
			'detail' => $state['text'],
		);
	}

	/**
	 * Fetch the jobs index and one job page, and check they are really ours.
	 *
	 * WHY THIS IS NOT COVERED BY THE TEST SUITE
	 * -----------------------------------------
	 * These two pages are the only place the plugin takes over the theme's
	 * template resolution, so whether they are correct depends on the site, not
	 * on this code: the theme kind, a page builder that owns the same filter, a
	 * WordPress older than the block-template API, an SEO plugin printing its
	 * own title. Every one of those failure modes returns HTTP 200, so uptime
	 * monitoring cannot see any of them, and no test here can either, because a
	 * test runs against one theme on one WordPress.
	 *
	 * The one machine that can tell is the site itself. So ask it.
	 *
	 * Deliberately narrow: it reports what is measurable and unambiguous, not a
	 * design opinion. A theme that renders the listing in a layout we would not
	 * have chosen passes. A page that lost the listing, printed two document
	 * titles, or fell into WordPress's legacy theme-compat shell does not.
	 *
	 * @return array{status:string,detail:string}
	 */
	public function careers_probe() {
		$jobs = get_posts(
			array(
				'post_type'   => JobPostType::POST_TYPE,
				'post_status' => 'publish',
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);
		if ( empty( $jobs ) ) {
			return array(
				'status' => 'skipped',
				'detail' => __( 'No published jobs to test with.', 'vakanssi' ),
			);
		}

		$single = $this->fetch_html( (string) get_permalink( (int) $jobs[0] ) );
		if ( isset( $single['status'] ) ) {
			return $single;
		}

		$problems = $this->page_problems( $single['body'], __( 'job page', 'vakanssi' ), true );

		// Whether the job page itself is at fault: only then can the layout
		// setting be the fix. Site Health reads it to word its advice.
		$job_page_faulty = ! empty( $problems );

		// The apply path is the whole point of the page, and a builder template
		// with no post-content area silently drops it.
		if ( false === strpos( $single['body'], 'vakanssi-apply' ) ) {
			$problems[]      = __( 'The job page rendered without the application form or Apply button.', 'vakanssi' );
			$job_page_faulty = true;
		}

		// Only meaningful while the built-in archive is the jobs index; in page
		// mode that URL is supposed to 404.
		$archive_problems  = array();
		$archive_by_plugin = false;
		if ( empty( vakanssi_setting( 'disable_archive', false ) ) ) {
			$archive_url = get_post_type_archive_link( JobPostType::POST_TYPE );
			if ( $archive_url ) {
				$archive = $this->fetch_html( (string) $archive_url );
				if ( isset( $archive['status'] ) ) {
					return $archive;
				}
				$archive_problems = $this->page_problems( $archive['body'], __( 'open-positions page', 'vakanssi' ), false );
				if ( false === strpos( $archive['body'], 'data-vakanssi-jobs' ) ) {
					$archive_problems[] = __( 'The open-positions page rendered without the Vakanssi listing, so it has no search or filters and does not hide closed roles.', 'vakanssi' );
				}
				// Who drew the page takes both signals. The page itself: a theme
				// builder hooked on template_include later than the plugin replaces
				// it without leaving a theme file to find, and prints no plugin
				// template class. The theme files: a theme or Site Editor copy of
				// the plugin's template keeps that class (it is a documented
				// styling hook) but is the theme's to fix. The class is matched in
				// a class attribute, so a stylesheet inlined into the page does not
				// count.
				$archive_by_plugin = 1 === preg_match( '/\bclass\s*=\s*["\'][^"\']*\bvakanssi-careers-archive\b/', $archive['body'] )
					&& self::archive_drawn_by_plugin();
			}
		}
		$problems = array_merge( $problems, $archive_problems );

		if ( $problems ) {
			return array(
				'status'            => 'theme_conflict',
				'detail'            => implode( ' ', $problems ),
				'job_page_hit'      => $job_page_faulty,
				'archive_hit'       => ! empty( $archive_problems ),
				'archive_by_plugin' => $archive_by_plugin,
			);
		}

		return array(
			'status' => 'pass',
			'detail' => '',
		);
	}

	/**
	 * GET one public URL over loopback and hand back its body.
	 *
	 * @param string $url URL to fetch.
	 * @return array{body:string}|array{status:string,detail:string}
	 */
	private function fetch_html( $url ) {
		if ( '' === $url ) {
			return array(
				'status' => 'skipped',
				'detail' => __( 'No public URL to test with.', 'vakanssi' ),
			);
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 15,
				'redirection' => 2,
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own loopback filter, applied as wp-includes/cron.php applies it; the URL is this site's.
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false, $url ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 'unreachable',
				'detail' => $response->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return array(
				'status' => 'blocked',
				'detail' => sprintf(
					/* translators: 1: URL, 2: HTTP status code. */
					__( '%1$s returned HTTP %2$d.', 'vakanssi' ),
					$url,
					$code
				),
			);
		}

		return array( 'body' => (string) wp_remote_retrieve_body( $response ) );
	}

	/**
	 * Whether the job page layout setting can change how a job page renders.
	 *
	 * Not read on a classic theme without header.php and footer.php (the plugin
	 * declines to host), on one that ships its own job template, on a block
	 * theme before WordPress 6.7 (no block template is registered), or on a
	 * block theme whose own or Site Editor job template wins.
	 *
	 * @return bool
	 */
	public static function layout_setting_can_help() {
		if ( wp_is_block_theme() ) {
			// Read only where block templates can be registered (WordPress 6.7+),
			// and only while the plugin's template is the one core resolves.
			return function_exists( 'register_block_template' ) && ! self::block_template_overridden( 'single-' . JobPostType::POST_TYPE );
		}
		// A theme that ships its own job template is looked up before the setting.
		if ( locate_template( array( 'single-' . JobPostType::POST_TYPE . '.php', 'vakanssi/single-' . JobPostType::POST_TYPE . '.php' ) ) ) {
			return false;
		}

		return ThemeShell::can_host_plugin_template();
	}

	/**
	 * Whether the plugin's own archive template is what draws the open-positions page.
	 *
	 * Asked the same way the job page is: from core, not guessed. On a classic
	 * theme the plugin template draws the page unless the theme ships its own
	 * archive-vakanssi_job.php or lacks header.php or footer.php (then the
	 * plugin declines, see CareersArchive::archive_template()). On a block
	 * theme it is the template core resolves, which needs WordPress 6.7+ and
	 * no theme file or Site Editor edit in the way.
	 *
	 * @return bool
	 */
	public static function archive_drawn_by_plugin() {
		if ( wp_is_block_theme() ) {
			return function_exists( 'register_block_template' ) && ! self::block_template_overridden( 'archive-' . JobPostType::POST_TYPE );
		}
		if ( locate_template( array( 'archive-' . JobPostType::POST_TYPE . '.php', 'vakanssi/archive-' . JobPostType::POST_TYPE . '.php' ) ) ) {
			return false;
		}

		return ThemeShell::can_host_plugin_template();
	}

	/**
	 * Whether core resolves a block template of this slug to something other
	 * than the one this plugin registers.
	 *
	 * A theme file (templates/single-vakanssi_job.html) and a template edited in
	 * the Site Editor both win over a plugin-registered template, and core then
	 * never reads the layout setting. Core is asked rather than guessed: it
	 * returns one template per slug, already resolved, and `source` says which
	 * layer won ('plugin', 'theme' or 'custom').
	 *
	 * @param string $slug Template slug.
	 * @return bool
	 */
	private static function block_template_overridden( $slug ) {
		$templates = get_block_templates( array( 'slug__in' => array( $slug ) ) );
		foreach ( $templates as $template ) {
			if ( $slug !== $template->slug ) {
				continue;
			}

			return ! ( 'plugin' === $template->source && 'vakanssi' === $template->plugin );
		}

		return false;
	}

	/**
	 * Faults visible in any rendered page, whatever the theme.
	 *
	 * Two document titles and the legacy theme-compat shell are the signature
	 * of a plugin template forced onto a theme that cannot host it: WordPress
	 * falls back to its own 2010-era header and footer, the real site chrome
	 * disappears, and the page still returns 200.
	 *
	 * @param string $body  Rendered HTML.
	 * @param string $label Human name for the page, for the message.
	 * @param bool   $is_job_page True for the single job page, the only page the
	 *                            job page layout setting controls. The open-positions
	 *                            page never gets layout advice: it follows the theme's
	 *                            own archive template or header.php and footer.php.
	 * @return string[]
	 */
	private function page_problems( $body, $label, $is_job_page ) {
		$problems    = array();
		$block_theme = wp_is_block_theme();

		if ( substr_count( $body, '<title' ) > 1 ) {
			$problems[] = sprintf(
				/* translators: %s: name of the affected page. */
				__( 'The %s printed more than one page title, which confuses search engines.', 'vakanssi' ),
				$label
			);
		}

		if ( false !== strpos( $body, 'id="headerimg"' ) ) {
			if ( $is_job_page && self::layout_setting_can_help() ) {
				$problems[] = sprintf(
					/* translators: %s: name of the affected page. */
					__( 'The %s lost your theme\'s header and footer and fell back to WordPress\'s built-in layout. Your theme may not be compatible; switching the job page layout to your theme\'s own template usually fixes it.', 'vakanssi' ),
					$label
				);
			} elseif ( $is_job_page && $block_theme ) {
				$problems[] = sprintf(
					/* translators: %s: name of the affected page. */
					__( 'The %s lost your theme\'s header and footer and fell back to WordPress\'s built-in layout. The job page layout setting does not control this page here. Check the single job template under Appearance, then Editor, then Templates, or ask your theme\'s developer.', 'vakanssi' ),
					$label
				);
			} elseif ( $is_job_page ) {
				$problems[] = sprintf(
					/* translators: %s: name of the affected page. */
					__( 'The %s lost your theme\'s header and footer and fell back to WordPress\'s built-in layout. The job page layout setting does not control this page here. Check that your theme has both header.php and footer.php, or ask its developer.', 'vakanssi' ),
					$label
				);
			} elseif ( ! $block_theme && ! ThemeShell::can_host_plugin_template() ) {
				// The plugin declined the theme, so the theme's own loop drew the
				// page and it is the missing header.php or footer.php that shows.
				$problems[] = sprintf(
					/* translators: %s: name of the affected page. */
					__( 'The %s lost your theme\'s header and footer and fell back to WordPress\'s built-in layout. Check that your theme has both header.php and footer.php, or ask its developer.', 'vakanssi' ),
					$label
				);
			} else {
				// Who draws the page, and what the layout setting does not do for
				// it, is the closing sentence of Site Health's verdict.
				$problems[] = sprintf(
					/* translators: %s: name of the affected page. */
					__( 'The %s lost your theme\'s header and footer and fell back to WordPress\'s built-in layout.', 'vakanssi' ),
					$label
				);
			}
		}

		return $problems;
	}

	/**
	 * POST a synthetic multipart application through the real endpoint.
	 *
	 * @return array
	 */
	public function apply_probe() {
		$jobs = get_posts(
			array(
				'post_type'   => 'vakanssi_job',
				'post_status' => 'publish',
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);
		if ( empty( $jobs ) ) {
			return array(
				'status' => 'skipped',
				'detail' => __( 'No published jobs to test with.', 'vakanssi' ),
			);
		}

		$marker   = ( new SpamGuard() )->issue_synthetic_marker();
		$boundary = 'vakanssi-probe-' . wp_generate_password( 12, false, false );
		$fields   = array(
			'action'             => 'vakanssi_apply',
			'job_id'             => (string) (int) $jobs[0],
			SpamGuard::SYNTHETIC => $marker,
		);

		$body = '';
		foreach ( $fields as $name => $value ) {
			$body .= '--' . $boundary . "\r\n";
			$body .= 'Content-Disposition: form-data; name="' . $name . '"' . "\r\n\r\n";
			$body .= $value . "\r\n";
		}
		$body .= '--' . $boundary . "\r\n";
		$body .= 'Content-Disposition: form-data; name="vakanssi_cv"; filename="probe.pdf"' . "\r\n";
		$body .= 'Content-Type: application/pdf' . "\r\n\r\n";
		$body .= "%PDF-1.4\n%%EOF\n\r\n";
		$body .= '--' . $boundary . '--' . "\r\n";

		$apply_url = admin_url( 'admin-post.php' );
		$response  = wp_remote_post(
			$apply_url,
			array(
				'timeout'     => 15,
				'redirection' => 0,
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own loopback filter, applied as wp-includes/cron.php applies it; the URL is this site's.
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false, $apply_url ),
				'headers'     => array( 'Content-Type' => 'multipart/form-data; boundary=' . $boundary ),
				'body'        => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 'unreachable',
				'detail' => $response->get_error_message(),
			);
		}

		$code     = (int) wp_remote_retrieve_response_code( $response );
		$location = (string) wp_remote_retrieve_header( $response, 'location' );

		if ( in_array( $code, array( 301, 302, 303 ), true ) && false !== strpos( $location, 'vakanssi_synth=ok' ) ) {
			return array(
				'status' => 'pass',
				'detail' => '',
			);
		}
		if ( in_array( $code, array( 301, 302, 303 ), true ) && false !== strpos( $location, 'vakanssi_synth=storage_unwritable' ) ) {
			// The request made it through the server and the form — the CV
			// storage directory itself refused the write-probe.
			return array(
				'status' => 'storage_unwritable',
				'detail' => '',
			);
		}
		if ( in_array( $code, array( 401, 403, 406, 418, 429, 503 ), true ) ) {
			return array(
				'status' => 'blocked',
				/* translators: %d: HTTP status code. */
				'detail' => sprintf( __( 'The request was rejected with HTTP %d before reaching WordPress.', 'vakanssi' ), $code ),
			);
		}
		if ( in_array( $code, array( 301, 302, 303 ), true ) ) {
			return array(
				'status' => 'form_error',
				'detail' => $location,
			);
		}
		return array(
			'status' => 'unexpected',
			/* translators: %d: HTTP status code. */
			'detail' => sprintf( __( 'Unexpected HTTP %d response.', 'vakanssi' ), $code ),
		);
	}

	/**
	 * GET the plugin's REST health route unauthenticated.
	 *
	 * Any JSON reply (payload or auth error) proves REST routing works; HTML or
	 * transport failure means something intercepted it.
	 *
	 * @return array
	 */
	public function rest_probe() {
		$health_url = rest_url( 'vakanssi/v1/health' );
		$response   = wp_remote_get(
			$health_url,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own loopback filter, applied as wp-includes/cron.php applies it; the URL is this site's.
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false, $health_url ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 'unreachable',
				'detail' => $response->get_error_message(),
			);
		}
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) || ( ! isset( $decoded['code'] ) && ! isset( $decoded['ok'] ) ) ) {
			return array(
				'status' => 'blocked',
				/* translators: %d: HTTP status code. */
				'detail' => sprintf( __( 'Non-REST response (HTTP %d). The REST API is likely blocked.', 'vakanssi' ), (int) wp_remote_retrieve_response_code( $response ) ),
			);
		}

		return $this->rest_handler_probe();
	}

	/**
	 * Second half of the REST check: does the route actually WORK for this user?
	 *
	 * The loopback above proves only that nothing between the browser and
	 * WordPress is blocking the namespace. It arrives with no cookies, so the
	 * permission callback rejects it and it returns a 401 without ever entering
	 * a handler. That is a real thing worth testing, and it is also why this row
	 * once reported "Working" while the same route returned a 500 to every
	 * administrator: the failure lived in code the loopback never reached.
	 *
	 * So the route is dispatched again in-process as the CURRENT user, which
	 * runs the permission callback and the handler for real. Throwables are
	 * caught rather than allowed to escape: a diagnostic that dies while
	 * diagnosing tells the operator nothing.
	 *
	 * @return array
	 */
	private function rest_handler_probe() {
		try {
			$result = rest_do_request( new \WP_REST_Request( 'GET', '/vakanssi/v1/health' ) );
		} catch ( \Throwable $e ) {
			return array(
				'status' => 'unexpected',
				/* translators: %s: error message. */
				'detail' => sprintf( __( 'The REST route reached WordPress but failed while running: %s', 'vakanssi' ), $e->getMessage() ),
			);
		}

		$status = $result->get_status();
		if ( $status >= 500 ) {
			return array(
				'status' => 'unexpected',
				/* translators: %d: HTTP status code. */
				'detail' => sprintf( __( 'The REST route reached WordPress but returned an error (HTTP %d).', 'vakanssi' ), (int) $status ),
			);
		}

		return array(
			'status' => 'pass',
			'detail' => '',
		);
	}

}
