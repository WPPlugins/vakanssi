<?php
/**
 * Site Health integration.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Admin;

use Vakanssi\Database\Repositories\EmailRepository;
use Vakanssi\Database\Repositories\FileRepository;
use Vakanssi\Modules\Intake\SpamGuard;
use Vakanssi\Modules\Privacy\PrivacyModule;
use Vakanssi\Security\Capabilities;
use Vakanssi\Support\ClientIp;
use Vakanssi\Support\RateCounter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers Vakanssi checks on the Tools → Site Health screen.
 */
final class SiteHealth {

	/**
	 * The collector this panel mirrors.
	 *
	 * Injected so a test can drive the real `debug_information` callback with a
	 * report of its own; nothing in production passes one. The Info tab must
	 * show exactly what the Support Report shows, so it must never build its own
	 * view of the install: that second writer is the drift hazard the class
	 * docblock on {@see add_debug_information()} exists to prevent.
	 *
	 * @var SupportReport
	 */
	private $report;

	/**
	 * @param SupportReport|null $report Collector to mirror; null builds the default.
	 */
	public function __construct( ?SupportReport $report = null ) {
		$this->report = $report ? $report : new SupportReport();
	}

	/**
	 * Rejected-as-expired applications in a week before this is reported.
	 *
	 * Not one: an occasional stale tab is normal, and a check that fires on
	 * ordinary noise is a check people learn to ignore. Five in a week is not
	 * noise -- on a site that gets five applications a week it is all of them.
	 */
	const STALE_FORM_THRESHOLD = 5;

	/**
	 * How many of the most-recently-uploaded file rows the file-integrity
	 * check scans. Bounded so this stays cheap on a large install — it is a
	 * "did the newest uploads survive" health signal, not an exhaustive audit.
	 */
	const FILES_TEST_LIMIT = 200;

	/**
	 * Support-report fields that must NOT ride along into a public paste,
	 * as `[ section title => [ field label, … ] ]`.
	 *
	 * Site Health → Info shares its data with {@see SupportReport} but not its
	 * audience: a support report goes into a private email, while core's "Copy
	 * site info to clipboard" is routinely pasted into public forums. These
	 * are fine in the former and not in the latter — the site owner's own
	 * address is an email address a scraper would love, and a custom storage
	 * dir is an absolute server path.
	 * Marked `private`, they still render in the tab for the admin reading it
	 * and are simply omitted from the copied text.
	 *
	 * Labels are matched as translated strings, built here with the same
	 * `__()` calls the report uses, so this stays correct in every locale.
	 * `SiteHealthDebugInfoTest` asserts each one still exists in the report,
	 * because a renamed label would silently stop matching and go public.
	 *
	 * @return array<string, array<int, string>>
	 */
	public static function private_field_labels() {
		return array(
			__( 'Email', 'vakanssi' )               => array( __( 'From address', 'vakanssi' ) ),
			__( 'Storage & files', 'vakanssi' )     => array( __( 'Custom storage dir', 'vakanssi' ) ),
		);
	}

	/**
	 * Contribute the support report to Site Health → Info.
	 *
	 * A thin adapter, deliberately: {@see SupportReport} is already the single
	 * source of truth for "what is this install's state", is gathered
	 * defensively so it survives a half-broken site, and is contract-tested to
	 * carry no candidate PII and no secrets. A second collector here would be
	 * the two-writer drift hazard, so this only reshapes what that one returns.
	 *
	 * Why it is worth having at all: core's Info tab is where admins and
	 * support threads look first, and a "copy site info" dump that says nothing
	 * about the plugin the thread is about costs a round trip.
	 *
	 * @param array<string, mixed> $info Core's debug information.
	 * @return array<string, mixed>
	 */
	public function add_debug_information( $info ) {
		$private = self::private_field_labels();
		$fields  = array();
		$index   = 0;

		foreach ( $this->report->sections() as $title => $rows ) {
			foreach ( $rows as $label => $value ) {
				++$index;
				// Core uses the key as an HTML id. sanitize_key() strips
				// non-ASCII wholesale, so a translated label (he_IL) can reduce
				// to '' and collide with every other removed label — hence the
				// index fallback and the collision suffix.
				$key = sanitize_key( $title . '_' . $label );
				if ( '' === $key || isset( $fields[ $key ] ) ) {
					$key = 'field_' . $index . ( '' !== $key ? '_' . $key : '' );
				}

				$fields[ $key ] = array(
					// Section and label joined directly rather than through a
					// translatable "%1$s: %2$s" — make-pot silently drops a
					// placeholder-only string, so that would ship a translator
					// comment no translator ever sees. Both halves are already
					// translated by the report itself.
					'label'   => $title . ': ' . $label,
					'value'   => (string) $value,
					'private' => isset( $private[ $title ] ) && in_array( $label, $private[ $title ], true ),
				);
			}
		}

		$info['vakanssi'] = array(
			'label'       => __( 'Vakanssi', 'vakanssi' ),
			'description' => esc_html__( 'Hiring plugin state: versions, database tables, CV storage, careers page, email, and scheduled tasks. Candidate data appears only as counts, never a name, address, or file. The same snapshot is available as one block under Hiring → Tools → Status.', 'vakanssi' ),
			'fields'      => $fields,
		);

		return $info;
	}

	/**
	 * Hook everything up.
	 */
	public function register() {
		add_filter( 'site_status_tests', array( $this, 'add_tests' ) );
		add_filter( 'debug_information', array( $this, 'add_debug_information' ) );
		// Core's Site Health JS builds the ajax action name from the async
		// test's `test` string with its (first) underscore swapped for a
		// hyphen: `'health-check-' + this.test.replace('_', '-')`. For our
		// `vakanssi_rest` test that is `health-check-vakanssi-rest`, NOT
		// `health-check-vakanssi_rest`. See wp-admin/js/site-health.js and
		// the class doc comment below for the verification trail.
		add_action( 'wp_ajax_health-check-vakanssi-rest', array( $this, 'async_rest_test' ) );
		add_action( 'wp_ajax_health-check-vakanssi-careers', array( $this, 'async_careers_test' ) );
	}

	/**
	 * Register tests.
	 *
	 * @param array $tests Site Health tests.
	 * @return array
	 */
	public function add_tests( $tests ) {
		$tests['direct']['vakanssi_storage']    = array(
			'label' => __( 'Vakanssi candidate files are protected', 'vakanssi' ),
			'test'  => array( $this, 'storage_test' ),
		);
		$tests['direct']['vakanssi_stale_form'] = array(
			'label' => __( 'Applications are not being rejected as expired', 'vakanssi' ),
			'test'  => array( $this, 'stale_form_test' ),
		);
		$tests['direct']['vakanssi_cron']       = array(
			'label' => __( 'Vakanssi scheduled tasks are running', 'vakanssi' ),
			'test'  => array( $this, 'cron_test' ),
		);
		// "are being SENT", not "delivered": what this can see is whether
		// wp_mail() accepted the handoff. Whether the message reached an inbox
		// depends on SPF, DKIM, DMARC and the receiving side, none of which the
		// site can observe. See email_test().
		$tests['direct']['vakanssi_email']      = array(
			'label' => __( 'Vakanssi emails are being sent', 'vakanssi' ),
			'test'  => array( $this, 'email_test' ),
		);
		$tests['direct']['vakanssi_challenge']  = array(
			'label' => __( 'Vakanssi anti-spam challenge is working', 'vakanssi' ),
			'test'  => array( $this, 'challenge_test' ),
		);
		$tests['direct']['vakanssi_upload_cap'] = array(
			'label' => __( 'CV upload size limit', 'vakanssi' ),
			'test'  => array( $this, 'upload_cap_test' ),
		);
		$tests['direct']['vakanssi_files']      = array(
			'label' => __( 'Vakanssi stored CV files are present', 'vakanssi' ),
			'test'  => array( $this, 'files_test' ),
		);
		$tests['direct']['vakanssi_egress']     = array(
			'label' => __( 'Outbound HTTP is available to Vakanssi', 'vakanssi' ),
			'test'  => array( $this, 'egress_test' ),
		);
		$tests['direct']['vakanssi_proxy']      = array(
			'label' => __( 'Visitor IP source', 'vakanssi' ),
			'test'  => array( $this, 'proxy_test' ),
		);
		$tests['direct']['vakanssi_database']   = array(
			'label' => __( 'Vakanssi database tables and indexes', 'vakanssi' ),
			'test'  => array( $this, 'database_test' ),
		);
		// Multisite, for a super admin who can delete sites: data left behind
		// by sites deleted while Vakanssi was not loaded.
		if ( \Vakanssi\Core\Multisite::can_manage_orphans() ) {
			$tests['direct']['vakanssi_deleted_sites'] = array(
				'label' => __( 'No data from deleted sites is stored', 'vakanssi' ),
				'test'  => array( $this, 'deleted_sites_test' ),
			);
		}
		// `test` here is a plain string, not a callable: WP_Site_Health only
		// runs `direct` tests server-side. `async` tests are localized as-is
		// to wp-admin/js/site-health.js, which posts to admin-ajax (or, when
		// `has_rest` is set, to the REST API — we don't set it, so this uses
		// the admin-ajax path handled by async_rest_test() below).
		$tests['async']['vakanssi_rest'] = array(
			'label' => __( 'Vakanssi REST API is reachable', 'vakanssi' ),
			'test'  => 'vakanssi_rest',
		);
		// Async for the same reason as the REST one: it makes real loopback
		// requests, and a site whose loopback is slow should not hold up the
		// whole Site Health page while it waits.
		$tests['async']['vakanssi_careers'] = array(
			'label' => __( 'Your open positions and job pages render correctly', 'vakanssi' ),
			'test'  => 'vakanssi_careers',
		);
		return $tests;
	}

	/**
	 * Shared result scaffold.
	 *
	 * @param string $test    Test id.
	 * @param string $label   Result label.
	 * @param string $status  good|recommended|critical.
	 * @param string $description Description HTML: escaped text, optionally in
	 *                            its own <p>s or with a link. Run through
	 *                            wp_kses_post() here, because Site Health prints
	 *                            it as given.
	 * @param string $actions     Extra action links (HTML) shown before the guide link.
	 * @return array
	 */
	private function result( $test, $label, $status, $description, $actions = '' ) {
		// A description that already carries its own paragraphs is not wrapped
		// again: a <p> inside a <p> is invalid and the browser closes the outer
		// one early, leaving an empty paragraph before the text.
		$description = wp_kses_post( $description );
		if ( 0 !== strpos( $description, '<p>' ) ) {
			$description = '<p>' . $description . '</p>';
		}

		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Vakanssi', 'vakanssi' ),
				'color' => 'blue',
			),
			'description' => $description,
			'actions'     => $actions . '<p><a href="' . esc_url( vakanssi_docs_url( 'security/server-compatibility' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Server compatibility guide', 'vakanssi' ) . '</a></p>',
			'test'        => $test,
		);
	}

	/**
	 * Candidate-file protection state.
	 *
	 * @return array
	 */
	public function storage_test() {
		$storage = vakanssi()->get( 'storage' );

		// Writability comes before the protection question: a storage path
		// that resolves nowhere also has no public URL, so without this gate
		// it counts as "outside the web root" and reports green while every
		// CV upload fails — the exact state a mistyped VAKANSSI_STORAGE_DIR
		// leaves a site in.
		if ( ! $storage->has_valid_location() ) {
			return $this->result(
				'vakanssi_storage',
				__( 'Vakanssi cannot store candidate files', 'vakanssi' ),
				'critical',
				esc_html( $storage->invalid_location_message() )
			);
		}

		if ( ! $storage->accepts_writes() ) {
			return $this->result(
				'vakanssi_storage',
				__( 'Vakanssi cannot store candidate files', 'vakanssi' ),
				'critical',
				sprintf(
					/* translators: %s: directory path. */
					esc_html__( 'The folder for uploaded CVs (%s) cannot be created or written, so applications with a CV attachment are failing. Check the path and its permissions, and the VAKANSSI_STORAGE_DIR constant if your wp-config.php defines it.', 'vakanssi' ),
					esc_html( $storage->base_dir() )
				)
			);
		}

		if ( $storage->is_outside_web_root() || $storage->is_http_verified() ) {
			return $this->result(
				'vakanssi_storage',
				__( 'Vakanssi candidate files are protected', 'vakanssi' ),
				'good',
				esc_html__( 'Uploaded CVs are stored outside the web root or confirmed blocked from direct download.', 'vakanssi' )
			);
		}

		// Measured and reachable is a different report from "we could not
		// measure it". The first is a confirmed exposure of candidate PII and
		// stays critical; the second is a check that did not run, which is
		// serious enough to surface but is not evidence of a leak.
		//
		// Critical only once something is at stake, the same state the
		// storage notice shows (StorageNotice::state()): before any job takes
		// applications and before any CV is stored nothing can leak yet, and
		// the finding is a setup step.
		$state = StorageNotice::state( $storage );
		if ( StorageNotice::STATE_SETUP_EXPOSED === $state ) {
			return $this->result(
				'vakanssi_storage',
				__( 'Finish one server setting before Vakanssi accepts applications', 'vakanssi' ),
				'recommended',
				esc_html__( 'Your web server hands out files from the folder where Vakanssi will keep applicants\' CVs. Nothing is exposed yet, because no job takes applications and no CV is stored. Add the generated server rule before you publish your first job.', 'vakanssi' )
			);
		}

		if ( StorageNotice::STATE_LIVE_EXPOSED === $state ) {
			return $this->result(
				'vakanssi_storage',
				__( 'Vakanssi candidate files can be downloaded directly', 'vakanssi' ),
				'critical',
				esc_html__( 'The folder holding candidate CVs answered a direct web request, so uploaded CVs can be downloaded by anyone who guesses a file name. Add the generated server rule to block it.', 'vakanssi' )
			);
		}

		return $this->result(
			'vakanssi_storage',
			__( 'Vakanssi could not confirm candidate files are protected', 'vakanssi' ),
			'recommended',
			esc_html__( 'Vakanssi could not confirm that candidate CVs are blocked from direct download. Either the site cannot request its own URLs, or the folder answered "not found" instead of "forbidden", which the check cannot tell apart from a wrong address. Add the generated server rule (it answers "forbidden").', 'vakanssi' )
		);
	}

	/**
	 * Retention purge freshness.
	 *
	 * Three states, not two — the same distinction the storage test above draws
	 * between "measured and bad" and "could not measure":
	 *
	 *  - the Privacy module is off, so no purge is scheduled and none will run;
	 *  - the purge has never completed, which is not the same as overdue;
	 *  - it has run, and the question is only how long ago.
	 *
	 * `cron_last_purge` is the only evidence a purge actually ran: WP-Cron
	 * reschedules a recurring event whether or not its callback completes (or is
	 * even registered), so `wp_next_scheduled()` keeps advancing on a site where
	 * the purge has never executed. Reading a missing stamp as "nothing to
	 * report" is what made a never-purged site report `good` on a GDPR
	 * compliance control.
	 *
	 * @return array
	 */
	public function cron_test() {
		// There used to be a branch here for "the Privacy module is switched
		// off, so nothing schedules or listens for the purge". Privacy is
		// pinned on now ({@see PrivacyModule::is_togglable()}), because a
		// switch that silently stops GDPR export, GDPR erasure and the
		// retention purge is not an option anyone should have. The state is
		// unreachable, so the branch would be untestable dead code claiming to
		// handle something that cannot happen.
		$next = wp_next_scheduled( PrivacyModule::CRON_HOOK );
		$last = (int) vakanssi_option( 'cron_last_purge', 0 );

		if ( $last <= 0 ) {
			// A brand new install has legitimately not reached its first run
			// yet, so the install age is what separates "not yet" from "never".
			if ( $next && ! $this->first_purge_overdue() ) {
				return $this->result(
					'vakanssi_cron',
					__( 'Vakanssi scheduled tasks are set up', 'vakanssi' ),
					'good',
					esc_html__( 'The daily data-retention purge is scheduled. It has not run yet, which is normal on a new install.', 'vakanssi' )
				);
			}

			return $this->result(
				'vakanssi_cron',
				__( 'The Vakanssi data-retention purge has never run', 'vakanssi' ),
				'recommended',
				esc_html__( 'No data-retention purge has ever completed on this site, so candidate data is being kept past its deadline. WP-Cron may be disabled or blocked; set up a real system cron job so candidate data is deleted on schedule.', 'vakanssi' )
			);
		}

		$stalled = ( $next && $next < time() - DAY_IN_SECONDS ) || $last < time() - 2 * DAY_IN_SECONDS;
		if ( $stalled ) {
			return $this->result(
				'vakanssi_cron',
				__( 'Vakanssi scheduled tasks are not running', 'vakanssi' ),
				'recommended',
				esc_html__( 'The daily data-retention purge has not run recently. WP-Cron may be disabled or blocked; set up a real system cron job so candidate data is deleted on schedule.', 'vakanssi' )
			);
		}
		return $this->result(
			'vakanssi_cron',
			__( 'Vakanssi scheduled tasks are running', 'vakanssi' ),
			'good',
			esc_html__( 'The daily data-retention purge is scheduled and running.', 'vakanssi' )
		);
	}

	/**
	 * Whether a site that has never recorded a purge is past due for one.
	 *
	 * The daily event is first scheduled an hour after activation, so two days
	 * without a recorded run means cron is not delivering it. The window matches
	 * the staleness threshold used for sites that have purged before.
	 *
	 * @return bool
	 */
	private function first_purge_overdue() {
		$installed = (string) vakanssi_option( 'installed_at', '' );
		if ( '' === $installed ) {
			return true; // Predates the install stamp: not a new install.
		}

		// installed_at is a GMT `Y-m-d H:i:s` string (Activator::provision()).
		$stamp = strtotime( $installed . ' UTC' );
		if ( ! $stamp ) {
			return true;
		}

		return $stamp < time() - 2 * DAY_IN_SECONDS;
	}

	/**
	 * A link to the Tools list of the emails behind a failure count, for a
	 * user who can open Tools, while that list has something in it.
	 *
	 * @return string HTML, or '' for a user Tools would turn away.
	 */
	private function failed_emails_link() {
		// The card renders only while it has rows: no link to a card that is
		// not there. It lists the same set this test counts.
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) || 0 === ( new EmailRepository() )->count_recent_failures( gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS ) ) ) {
			return '';
		}
		$url = admin_url( 'admin.php?page=vakanssi-tools&tab=status' ) . '#card-failed-emails';
		return '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'See which emails failed', 'vakanssi' ) . '</a></p>';
	}

	/**
	 * Recent email failures.
	 *
	 * Two different problems wear the same `failed` status, and they need
	 * different advice, so they are counted and reported separately. A refused
	 * send means the mail transport said no, and an SMTP plugin is the fix. An
	 * abandoned send means the PHP request died before it could report an
	 * outcome ({@see EmailRepository::ERROR_ABANDONED}), which is a timeout or
	 * memory problem and may not have lost the message at all. Reporting the
	 * second as the first sent owners to configure mail that was working.
	 *
	 * @return array
	 */
	public function email_test() {
		$since     = gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS );
		$emails    = new EmailRepository();
		$failed    = $emails->count_failed_since( $since );
		$abandoned = $emails->count_abandoned_since( $since );

		if ( $failed > 0 ) {
			$message = sprintf(
				/* translators: %d: number of failed emails. */
				_n( '%d email failed to send in the last 7 days. Your host may restrict PHP mail; configure an SMTP or API mailer plugin.', '%d emails failed to send in the last 7 days. Your host may restrict PHP mail; configure an SMTP or API mailer plugin.', $failed, 'vakanssi' ),
				$failed
			);

			if ( $abandoned > 0 ) {
				$message .= ' ' . sprintf(
					/* translators: %d: number of emails whose send was cut short. */
					_n( '%d more was cut short by a request that ended early, which usually means a PHP timeout or memory limit.', '%d more were cut short by a request that ended early, which usually means a PHP timeout or memory limit.', $abandoned, 'vakanssi' ),
					$abandoned
				);
			}

			return $this->result(
				'vakanssi_email',
				__( 'Some Vakanssi emails failed to send', 'vakanssi' ),
				'recommended',
				esc_html( $message ),
				$this->failed_emails_link()
			);
		}

		if ( $abandoned > 0 ) {
			return $this->result(
				'vakanssi_email',
				__( 'Some Vakanssi emails were cut short', 'vakanssi' ),
				'recommended',
				esc_html(
					sprintf(
						/* translators: %d: number of emails whose send was cut short. */
						_n( '%d email was cut short in the last 7 days: the request ended before the send finished, so it may or may not have arrived. This usually means a PHP timeout or memory limit rather than a mail problem.', '%d emails were cut short in the last 7 days: the request ended before the send finished, so they may or may not have arrived. This usually means a PHP timeout or memory limit rather than a mail problem.', $abandoned, 'vakanssi' ),
						$abandoned
					)
				),
				$this->failed_emails_link()
			);
		}

		// Nothing failed AND nothing succeeded is not a pass. "No failed sends"
		// was reported as proof that email works, which is equally true of a
		// site that has never sent one: a fresh install, or one whose apply form
		// is broken so no mail is ever generated, got a green tick for its
		// email. Say there is nothing to judge instead of judging it well.
		if ( 0 === $emails->count_sent_since( $since ) ) {
			return $this->result(
				'vakanssi_email',
				__( 'No Vakanssi emails sent yet', 'vakanssi' ),
				'good',
				esc_html__( 'Nothing has been sent in the last 7 days, so there is nothing to judge. Use the email test under Hiring, Tools to check your site can send at all.', 'vakanssi' )
			);
		}

		// "Sent", not "delivered": a successful wp_mail() is a handoff to the
		// transport. Whether the message reached an inbox depends on SPF, DKIM,
		// DMARC and the receiving server, none of which this site can see.
		return $this->result(
			'vakanssi_email',
			__( 'Vakanssi emails are being sent', 'vakanssi' ),
			'good',
			esc_html__( 'No failed sends in the last 7 days. This confirms your site handed each message to its mail transport; whether they reached an inbox, or landed in spam, it cannot see.', 'vakanssi' )
		);
	}

	/**
	 * Whether the anti-spam challenge is known to be working.
	 *
	 * Site Health had no view of this at all, so the one gate that can refuse
	 * EVERY applicant was invisible on the screen an owner checks first. A site
	 * key scoped to the wrong hostname renders nothing and refuses everyone.
	 *
	 * Delegates to {@see CompatibilityProbe::challenge_probe()} rather than
	 * re-deriving the verdict, which in turn reads
	 * {@see \Vakanssi\Modules\Intake\Spam\AntispamSettings::status_line()} — one
	 * owner for this sentence across all three screens that state it.
	 *
	 * @return array
	 */
	public function challenge_test() {
		$row = ( new CompatibilityProbe() )->challenge_probe();

		if ( 'pass' === $row['status'] || 'skipped' === $row['status'] ) {
			return $this->result(
				'vakanssi_challenge',
				'skipped' === $row['status']
					? __( 'No Vakanssi anti-spam challenge is switched on', 'vakanssi' )
					: __( 'Vakanssi anti-spam challenge is working', 'vakanssi' ),
				'good',
				esc_html( $row['detail'] )
			);
		}

		return $this->result(
			'vakanssi_challenge',
			__( 'Vakanssi anti-spam challenge is not confirmed working', 'vakanssi' ),
			'recommended',
			esc_html(
				sprintf(
					/* translators: %s: the provider's own status sentence, e.g. "Last test failed: ...". */
					__( '%s Until it is confirmed, applicants may be refused by a challenge they cannot complete. Test the keys under Hiring, Settings, Application form.', 'vakanssi' ),
					$row['detail']
				)
			)
		);
	}

	/**
	 * Server upload cap vs configured CV size.
	 *
	 * @return array
	 */
	public function upload_cap_test() {
		$server  = min( wp_convert_hr_to_bytes( (string) ini_get( 'upload_max_filesize' ) ), wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) ) );
		$setting = (int) vakanssi_setting( 'cv_max_upload_mb', 5 ) * MB_IN_BYTES;
		if ( $server >= $setting ) {
			return $this->result(
				'vakanssi_upload_cap',
				__( 'CV upload size limit is sufficient', 'vakanssi' ),
				'good',
				esc_html__( 'The server allows uploads at least as large as your configured CV limit.', 'vakanssi' )
			);
		}
		return $this->result(
			'vakanssi_upload_cap',
			__( 'The server limits CV uploads below your setting', 'vakanssi' ),
			'recommended',
			esc_html(
				sprintf(
					/* translators: 1: server limit in MB, 2: configured limit in MB. */
					__( 'PHP limits uploads to %1$s MB but Vakanssi is configured for %2$s MB. Candidates with larger CVs will see an error; raise upload_max_filesize/post_max_size or lower the setting.', 'vakanssi' ),
					number_format_i18n( $server / MB_IN_BYTES, 1 ),
					number_format_i18n( $setting / MB_IN_BYTES, 1 )
				)
			)
		);
	}

	/**
	 * Stored-CV byte integrity: whether the most recently uploaded files still
	 * resolve to real bytes in protected storage. A missing file usually means
	 * an incomplete storage migration or restore-from-backup that dropped the
	 * storage directory without the database (or vice versa).
	 *
	 * Bounded to the {@see FILES_TEST_LIMIT} newest rows — a full-table scan on
	 * every Site Health load does not scale, and a fresh problem always shows
	 * up in the newest uploads first.
	 *
	 * @return array
	 */
	public function files_test() {
		$storage = vakanssi()->get( 'storage' );

		// With an unusable location every file would read as "missing" and the
		// advice about a storage migration or restore would be wrong. The
		// storage check above already says what to fix.
		if ( ! $storage->has_valid_location() ) {
			return $this->result(
				'vakanssi_files',
				__( 'Vakanssi could not check stored CV files', 'vakanssi' ),
				'recommended',
				esc_html__( 'The storage location is not valid, so stored CV files cannot be reached or checked. Fix the storage location reported above first.', 'vakanssi' )
			);
		}

		$rows = ( new FileRepository() )->newest( self::FILES_TEST_LIMIT );

		$missing = 0;
		foreach ( $rows as $row ) {
			if ( false === $storage->resolve_path( $row['path'] ) ) {
				++$missing;
			}
		}

		// CVs still in a previous storage folder are found there (downloads,
		// erasure, retention and uninstall all look), but the site owner should
		// move them. Counted here and on the Tools status card only.
		$previous = $storage->previous_location_notes();

		if ( 0 === $missing && array() !== $previous ) {
			return $this->result(
				'vakanssi_files',
				__( 'Some CVs are still in the previous storage folder', 'vakanssi' ),
				'recommended',
				esc_html( implode( ' ', $previous ) )
			);
		}

		if ( 0 === $missing ) {
			return $this->result(
				'vakanssi_files',
				__( 'Vakanssi stored CV files are present', 'vakanssi' ),
				'good',
				esc_html(
					sprintf(
						/* translators: %d: number of most-recently-uploaded file rows checked. */
						__( 'Checked the %d most recently uploaded files and every one resolved to its stored bytes.', 'vakanssi' ),
						count( $rows )
					)
				)
			);
		}

		return $this->result(
			'vakanssi_files',
			__( 'Some stored CV files are missing', 'vakanssi' ),
			'recommended',
			esc_html(
				sprintf(
					/* translators: 1: number of missing files, 2: number of most-recently-uploaded file rows checked. */
					__( '%1$d of the %2$d most recently uploaded files could not be found in storage. This usually means a storage migration or restore left the database and the file directory out of sync. Check that the configured storage location still holds these files, or restore it from backup.', 'vakanssi' ),
					$missing,
					count( $rows )
				) . ( array() !== $previous ? ' ' . implode( ' ', $previous ) : '' )
			)
		);
	}

	/**
	 * Data left behind by deleted sites ({@see \Vakanssi\Core\Multisite::orphaned_sites()}).
	 * Registered only for a super admin who can delete sites, on multisite.
	 *
	 * @return array
	 */
	public function deleted_sites_test() {
		$found = ( new \Vakanssi\Core\Multisite() )->orphaned_sites( false );
		$link  = '<a href="' . esc_url( DeletedSites::data_url() ) . '">' . esc_html__( 'Review and remove it under Hiring → Tools → Data.', 'vakanssi' ) . '</a>';

		if ( $found['error'] ) {
			return $this->result(
				'vakanssi_deleted_sites',
				__( 'Vakanssi could not check for data from deleted sites', 'vakanssi' ),
				'recommended',
				esc_html__( 'The database returned an error while Vakanssi listed the tables of deleted sites. Reload this page to try again.', 'vakanssi' )
			);
		}

		if ( array() === $found['sites'] ) {
			return $this->result(
				'vakanssi_deleted_sites',
				__( 'No data from deleted sites is stored', 'vakanssi' ),
				'good',
				esc_html__( 'No site deleted from this network left Vakanssi candidate data behind.', 'vakanssi' )
			);
		}

		return $this->result(
			'vakanssi_deleted_sites',
			DeletedSites::headline( count( $found['sites'] ) ),
			'recommended',
			esc_html( self::deleted_sites_copy( $found['sites'] ) ) . ' ' . $link
		);
	}

	/**
	 * What the Site Health result says is left: candidate records when any
	 * listed site still has its candidates table; otherwise the list of CV
	 * files when a files table is left; otherwise other hiring records.
	 *
	 * @param array<int, array<string, mixed>> $sites Listed sites.
	 * @return string
	 */
	private static function deleted_sites_copy( array $sites ) {
		$count   = count( $sites );
		$records = false;
		$files   = false;
		foreach ( $sites as $site ) {
			$tables  = isset( $site['tables'] ) ? (array) $site['tables'] : array();
			$records = $records || in_array( 'candidates', $tables, true );
			$files   = $files || in_array( 'files', $tables, true );
		}

		if ( $records ) {
			return _n(
				'This site was deleted while Vakanssi could not clean up after it, so its candidate records, and possibly CV files, are still on the server.',
				'These sites were deleted while Vakanssi could not clean up after them, so candidate records, and possibly CV files, are still on the server.',
				$count,
				'vakanssi'
			);
		}

		if ( $files ) {
			return _n(
				'Hiring records of this deleted site, such as its list of CV files, are still in the database, and the files may still be on the server.',
				'Hiring records of these deleted sites, such as their lists of CV files, are still in the database, and the files may still be on the server.',
				$count,
				'vakanssi'
			);
		}

		return _n(
			'Hiring records of this deleted site are still in the database.',
			'Hiring records of these deleted sites are still in the database.',
			$count,
			'vakanssi'
		);
	}

	/**
	 * WP_HTTP_BLOCK_EXTERNAL handling.
	 *
	 * @return array
	 */
	public function egress_test() {
		if ( ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL ) {
			return $this->result(
				'vakanssi_egress',
				__( 'Outbound HTTP is available to Vakanssi', 'vakanssi' ),
				'good',
				esc_html__( 'WordPress can make the outbound and loopback requests Vakanssi uses for spam checks and self-verification.', 'vakanssi' )
			);
		}
		// Ask core whether a request to this site would be blocked, rather than
		// re-deriving its rules: WP_Http::block_request() lets a request to
		// localhost or to the siteurl host through even when
		// WP_ACCESSIBLE_HOSTS is unset, unless `block_local_requests` says
		// otherwise, and matches the WP_ACCESSIBLE_HOSTS wildcards
		// (wp-includes/class-wp-http.php). A substring search of that
		// constant missed the first rule and reported a site that can reach
		// itself as critically blocked.
		if ( ! ( new \WP_Http() )->block_request( home_url( '/' ) ) ) {
			return $this->result(
				'vakanssi_egress',
				__( 'Outbound HTTP is restricted but loopbacks are allowed', 'vakanssi' ),
				'recommended',
				esc_html__( 'WP_HTTP_BLOCK_EXTERNAL is enabled. Vakanssi self-checks work, but add your captcha host to WP_ACCESSIBLE_HOSTS if you use those features.', 'vakanssi' )
			);
		}
		// Core answers a request to localhost or to the siteurl host from the
		// `block_local_requests` filter alone, before WP_ACCESSIBLE_HOSTS is
		// read, so for such a host adding it to that constant changes nothing.
		$host     = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$site     = (string) wp_parse_url( site_url(), PHP_URL_HOST );
		$is_local = '' !== $host && ( 'localhost' === $host || $site === $host );
		if ( $is_local ) {
			return $this->result(
				'vakanssi_egress',
				__( 'Outbound HTTP is blocked for Vakanssi', 'vakanssi' ),
				'critical',
				esc_html__( 'WP_HTTP_BLOCK_EXTERNAL is enabled and a block_local_requests filter blocks requests to your own site, so Vakanssi cannot verify CV-file protection or run its compatibility test. Remove that filter, or let it allow requests to your own site.', 'vakanssi' )
			);
		}

		return $this->result(
			'vakanssi_egress',
			__( 'Outbound HTTP is blocked for Vakanssi', 'vakanssi' ),
			'critical',
			esc_html__( 'WP_HTTP_BLOCK_EXTERNAL is enabled and your own site is not in WP_ACCESSIBLE_HOSTS, so Vakanssi cannot verify CV-file protection or run its compatibility test. Add your own hostname to WP_ACCESSIBLE_HOSTS.', 'vakanssi' )
		);
	}

	/**
	 * Whether the configured proxy mode matches what the server actually sees.
	 *
	 * @return array
	 */
	public function proxy_test() {
		$mode    = (string) vakanssi_setting( 'proxy_mode', 'off' );
		$has_cf  = ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] );
		$has_xff = ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] );

		if ( 'off' === $mode && ( $has_cf || $has_xff ) ) {
			return $this->result(
				'vakanssi_proxy',
				__( 'This site looks like it is behind a proxy', 'vakanssi' ),
				'recommended',
				esc_html__( 'Requests carry proxy headers (e.g. Cloudflare or a reverse proxy) but Vakanssi is set to use the direct connection IP, so every visitor may share one rate-limit bucket. Set the visitor IP source under Settings to match your proxy.', 'vakanssi' )
			);
		}

		if ( 'cloudflare' === $mode && ! $has_cf ) {
			return $this->result(
				'vakanssi_proxy',
				__( 'Cloudflare mode is on but no Cloudflare header was seen', 'vakanssi' ),
				'recommended',
				esc_html__( 'Vakanssi is set to trust the Cloudflare visitor-IP header, but this request did not include one. If the site is not actually served through Cloudflare, change the visitor IP source back to the direct connection.', 'vakanssi' )
			);
		}

		// A forwarded header is only believed when the request actually arrived
		// from a proxy this site trusts, so an extra hop in front of the origin
		// (a load balancer, a second reverse proxy) silently drops every visitor
		// into one shared rate-limit bucket. Say so rather than degrade quietly.
		$peer = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( 'off' !== $mode && ( $has_cf || $has_xff ) && ! ClientIp::peer_is_trusted( $peer, $mode ) ) {
			return $this->result(
				'vakanssi_proxy',
				__( 'Forwarded visitor IPs are being ignored', 'vakanssi' ),
				'recommended',
				esc_html__( 'This request carries a forwarded visitor-IP header, but it did not arrive from a proxy Vakanssi trusts, so the header is ignored and every visitor shares one rate-limit bucket. If a load balancer or a second reverse proxy sits in front of this site, list its address in a VAKANSSI_TRUSTED_PROXIES constant in wp-config.php.', 'vakanssi' )
			);
		}

		// The other half of the same problem, and the one nothing else can see:
		// only the closest hop of an X-Forwarded-For chain was observed rather
		// than claimed, so with a CDN in front of a load balancer the address
		// Vakanssi uses is the CDN's, not the visitor's, until the outer hops
		// are declared. Reported only when a chain is actually present, so an
		// ordinary single-proxy site stays quiet.
		if ( 'forwarded' === $mode && $has_xff && ! ClientIp::trusted_proxies( $mode ) ) {
			$hops = substr_count( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ), ',' );
			if ( $hops > 0 ) {
				return $this->result(
					'vakanssi_proxy',
					__( 'More than one proxy is forwarding to this site', 'vakanssi' ),
					'recommended',
					esc_html__( 'Requests arrive through a chain of proxies, and Vakanssi can only verify the closest one, so visitors behind the outer proxy may share a rate-limit bucket. List the addresses of the proxies further out (a CDN, a load balancer) in a VAKANSSI_TRUSTED_PROXIES constant in wp-config.php.', 'vakanssi' )
				);
			}
		}

		return $this->result(
			'vakanssi_proxy',
			__( 'Visitor IP source looks correct', 'vakanssi' ),
			'good',
			esc_html__( 'Vakanssi’s visitor-IP setting matches what the server reports, so application rate-limiting sees real visitor addresses.', 'vakanssi' )
		);
	}

	/**
	 * Database schema completeness: every Vakanssi table exists and every
	 * UNIQUE index that closes a duplicate-row race is genuinely in place.
	 *
	 * The REST health route and the admin Status screen already fail on this
	 * (see HealthController / Admin::render_system_status()); Site Health is
	 * where a site owner or a host's support tech actually looks, so it must
	 * tell the same story rather than stay silent.
	 *
	 * @return array
	 */
	public function database_test() {
		/** @var \Vakanssi\Database\Migrator $migrator */
		$migrator = vakanssi()->get( 'migrator' );

		if ( ! $migrator->all_tables_exist() ) {
			return $this->result(
				'vakanssi_database',
				__( 'A Vakanssi database table is missing', 'vakanssi' ),
				'critical',
				esc_html__( 'One or more of the plugin’s database tables could not be created. Hiring data cannot be stored reliably until this is fixed. Vakanssi retries the migration automatically on the next page load; if this persists, check your database user’s CREATE privileges.', 'vakanssi' )
			);
		}

		$missing_indexes = $migrator->missing_unique_indexes();
		if ( array() !== $missing_indexes ) {
			return $this->result(
				'vakanssi_database',
				__( 'A Vakanssi database safeguard is missing', 'vakanssi' ),
				'critical',
				sprintf(
					/* translators: %s: comma-separated list of missing database index names. */
					esc_html__( 'Missing UNIQUE index(es): %s. Duplicate rows are possible under concurrent writes until this is fixed. Vakanssi retries the migration automatically on the next page load; if this persists, check your database user’s ALTER privileges.', 'vakanssi' ),
					esc_html( implode( ', ', $missing_indexes ) )
				)
			);
		}

		return $this->result(
			'vakanssi_database',
			__( 'Vakanssi database tables and indexes are in place', 'vakanssi' ),
			'good',
			esc_html__( 'Every plugin table exists and the duplicate-prevention indexes are in place.', 'vakanssi' )
		);
	}

	/**
	 * Async REST reachability (Site Health JS posts to admin-ajax).
	 *
	 * The nonce action name (`health-check-site-status`) and the ajax action
	 * name (`wp_ajax_health-check-vakanssi-rest`, registered in register()
	 * above) both come from wp-admin/js/site-health.js's
	 * maybeRunNextAsyncTest(): it posts `_wpnonce: SiteHealth.nonce.site_status`
	 * — localized in class-wp-site-health.php as
	 * `wp_create_nonce( 'health-check-site-status' )` — and
	 * `action: 'health-check-' + this.test.replace( '_', '-' )`.
	 */
	public function async_rest_test() {
		check_ajax_referer( 'health-check-site-status' );
		if ( ! current_user_can( 'view_site_health_checks' ) ) {
			wp_send_json_error();
		}
		$probe = ( new CompatibilityProbe() )->rest_probe();
		$good  = ( 'pass' === $probe['status'] );
		wp_send_json_success(
			$this->result(
				'vakanssi_rest',
				$good ? __( 'Vakanssi REST API is reachable', 'vakanssi' ) : __( 'The WordPress REST API is blocked for Vakanssi', 'vakanssi' ),
				$good ? 'good' : 'critical',
				$good
					? esc_html__( 'The vakanssi/v1 REST namespace responds normally.', 'vakanssi' )
					: esc_html__( 'The admin boards need the vakanssi/v1 REST namespace. A security plugin or firewall is blocking it; allow that namespace.', 'vakanssi' )
			)
		);
	}

	/**
	 * Does the site's own theme still render the two candidate-facing pages?
	 *
	 * The jobs index and the job page are the only surfaces where this plugin
	 * takes over template resolution, so their correctness is a property of the
	 * SITE: the theme kind, a page builder claiming the same filter, a
	 * WordPress older than the block-template API, an SEO plugin printing a
	 * second title. Every one of those still returns HTTP 200, so neither
	 * uptime monitoring nor this plugin's test suite can see them. Only the
	 * running site can, so it asks itself.
	 *
	 * @return void
	 */
	public function async_careers_test() {
		check_ajax_referer( 'health-check-site-status' );
		if ( ! current_user_can( 'view_site_health_checks' ) ) {
			wp_send_json_error();
		}

		wp_send_json_success( $this->careers_result( ( new CompatibilityProbe() )->careers_probe() ) );
	}

	/**
	 * Warn when applications are being rejected because the form was expired.
	 *
	 * The apply form carries a signed timestamp and a submission older than
	 * SpamGuard::max_seconds() (two days by default) is refused. One of those is
	 * somebody who left a tab open. A stream of them is always the same cause: a
	 * page cache whose lifespan outlives the token, so every visitor is served a
	 * form that is already expired and EVERY anonymous application fails.
	 *
	 * That failure is invisible from the admin side, which is the point of this
	 * test. A rejected application is not an application: nothing appears in the
	 * inbox, no email is sent, and the only person who knows is the candidate who
	 * was told to reload and lost the CV they had attached.
	 *
	 * Threshold rather than any-nonzero, because the occasional stale tab is
	 * normal and a check that cries wolf gets ignored.
	 *
	 * @return array
	 */
	public function stale_form_test() {
		$stale = RateCounter::get( SpamGuard::STALE_KEY );

		if ( $stale < self::STALE_FORM_THRESHOLD ) {
			return $this->result(
				'vakanssi_stale_form',
				__( 'Applications are not being rejected as expired', 'vakanssi' ),
				'good',
				esc_html__( 'Candidates are able to submit the application form normally.', 'vakanssi' )
			);
		}

		return $this->result(
			'vakanssi_stale_form',
			__( 'Applications are being rejected because the form had expired', 'vakanssi' ),
			'critical',
			'<p>' . sprintf(
				/* translators: %d: number of rejected applications. */
				esc_html( _n( '%d application was refused in the past week because the page it was sent from had been open, or cached, for longer than two days. The candidate was asked to send it again: their answers were usually kept, but they had to attach their CV again.', '%d applications were refused in the past week because the page they were sent from had been open, or cached, for longer than two days. Those candidates were asked to send them again: their answers were usually kept, but they had to attach their CV again.', $stale, 'vakanssi' ) ),
				(int) $stale
			) . '</p><p>' . esc_html__( 'This almost always means a page cache is holding your job pages longer than that. Set your caching plugin or CDN to expire pages within two days, rather than never.', 'vakanssi' ) . '</p>'
		);
	}

	/**
	 * Turn a careers probe verdict into a Site Health result.
	 *
	 * Split out of the ajax handler so every branch can be tested; the handler
	 * itself is now only auth plus send.
	 *
	 * WHY THE BRANCHES ARE NOT COLLAPSED
	 * ----------------------------------
	 * This used to be `skipped`, `pass`, and one catch-all for everything else
	 * that said "your job pages are not rendering the way they should" and
	 * advised switching the job page layout. `unreachable` and `blocked` fell
	 * into it, and neither is a theme fault:
	 *
	 * - `unreachable` means the site could not fetch its own URL. That is a
	 *   blocked or broken loopback, which is common enough on locked-down
	 *   hosting that WordPress ships its own loopback test for it. Telling that
	 *   operator their theme is broken sends them to change a setting that
	 *   cannot help, and teaches them to distrust the check.
	 * - `blocked` means a non-200 came back. On a staging site behind HTTP auth
	 *   that is a 401 for every URL, theme included.
	 *
	 * The probe layer always reported these correctly (see CareersProbeTest);
	 * only this mapping threw the distinction away.
	 *
	 * @param array<string, string> $probe Verdict from CompatibilityProbe::careers_probe().
	 * @return array<string, mixed>
	 */
	public function careers_result( array $probe ) {
		$status = isset( $probe['status'] ) ? $probe['status'] : '';
		$detail = isset( $probe['detail'] ) ? (string) $probe['detail'] : '';

		if ( 'skipped' === $status ) {
			return $this->result(
				'vakanssi_careers',
				__( 'No published jobs to check yet', 'vakanssi' ),
				'good',
				esc_html__( 'Publish a job and run this check again to confirm your theme renders it correctly.', 'vakanssi' )
			);
		}

		if ( 'pass' === $status ) {
			return $this->result(
				'vakanssi_careers',
				__( 'Your open positions and job pages render correctly', 'vakanssi' ),
				'good',
				esc_html__( 'Both pages loaded with your theme around them, one page title each, the listing in place and the application form present.', 'vakanssi' )
			);
		}

		if ( 'unreachable' === $status ) {
			return $this->result(
				'vakanssi_careers',
				__( 'Vakanssi could not load your job pages to check them', 'vakanssi' ),
				'recommended',
				'<p>' . esc_html__( 'This check works by asking your site for its own job page, and that request did not arrive. It usually means your server blocks requests to itself, which some hosts do by default. It does not mean anything is wrong with your job pages: visit one yourself to confirm.', 'vakanssi' ) . '</p>'
					. '<p>' . esc_html__( 'WordPress reported:', 'vakanssi' ) . ' ' . esc_html( $detail ) . '</p>'
			);
		}

		if ( 'blocked' === $status ) {
			return $this->result(
				'vakanssi_careers',
				__( 'Vakanssi could not read your job pages to check them', 'vakanssi' ),
				'recommended',
				'<p>' . esc_html__( 'Your site answered, but not with a normal page. On a staging site behind a password every URL answers this way, in which case nothing is wrong. Otherwise open the address below yourself and see what it does.', 'vakanssi' ) . '</p>'
					. '<p>' . esc_html( $detail ) . '</p>'
			);
		}

		return $this->result(
			'vakanssi_careers',
			__( 'Your job pages are not rendering the way they should', 'vakanssi' ),
			'recommended',
			'<p>' . esc_html( $detail ) . '</p><p>' . $this->layout_advice( $probe ) . '</p>'
		);
	}

	/**
	 * The closing sentence of the careers verdict, true for the page at fault.
	 *
	 * The job page layout setting changes the single job page only. A fault on
	 * the open-positions page alone is the theme's or page builder's to fix, and
	 * it must not be told the setting is irrelevant to the whole site when it is
	 * only irrelevant to that page. A verdict stored before `job_page_hit`
	 * existed is treated as a job page fault, as it was then.
	 *
	 * @param array<string, mixed> $probe Verdict from CompatibilityProbe::careers_probe().
	 * @return string Escaped text.
	 */
	private function layout_advice( array $probe ) {
		// A verdict stored before `job_page_hit` existed counts as a job page fault.
		$archive_only = array_key_exists( 'job_page_hit', $probe ) && empty( $probe['job_page_hit'] );

		if ( $archive_only ) {
			// The probe detail has already named the fault, so this adds only what
			// the setting does not do and who draws the page.
			return $this->archive_advice( $probe );
		}

		$both = ! empty( $probe['archive_hit'] );

		if ( ! CompatibilityProbe::layout_setting_can_help() ) {
			$advice = esc_html__( 'This is usually a theme or page-builder conflict. The job page layout setting does not apply to your site, so changing it will not help. Check the theme or page builder.', 'vakanssi' );

			// Both pages at fault: the setting is already ruled out for the
			// whole site, so only who draws the open-positions page is left.
			if ( $both ) {
				$advice .= ' ' . ( $this->archive_by_plugin( $probe )
					? esc_html__( 'Vakanssi\'s own template draws the open-positions page here, so for that page look for another plugin adding output to it.', 'vakanssi' )
					: esc_html__( 'Your theme or page builder draws the open-positions page, so check its template for it.', 'vakanssi' ) );
			}

			return $advice;
		}

		$advice = esc_html__( 'This is usually a theme or page-builder conflict. Try switching the job page layout to your theme\'s own template under Hiring, then Settings, then Jobs & Careers.', 'vakanssi' );

		// Both pages at fault: the advice above is for the job page, so the
		// open-positions page still needs its own.
		if ( $both ) {
			$advice .= ' ' . $this->archive_advice( $probe );
		}

		return $advice;
	}

	/**
	 * Whether the plugin's own template drew the open-positions page.
	 *
	 * Read from the verdict (`archive_by_plugin`, measured on the fetched
	 * page); a verdict without that key asks the theme files instead.
	 *
	 * @param array<string, mixed> $probe Verdict from CompatibilityProbe::careers_probe().
	 * @return bool
	 */
	private function archive_by_plugin( array $probe ) {
		return array_key_exists( 'archive_by_plugin', $probe )
			? ! empty( $probe['archive_by_plugin'] )
			: CompatibilityProbe::archive_drawn_by_plugin();
	}

	/**
	 * What the layout setting does not do for the open-positions page, and who draws it.
	 *
	 * Who draws it is read from the fetched page (`archive_by_plugin`); a
	 * verdict stored before that key existed asks the theme files instead.
	 *
	 * @param array<string, mixed> $probe Verdict from CompatibilityProbe::careers_probe().
	 * @return string Escaped text.
	 */
	private function archive_advice( array $probe ) {
		return $this->archive_by_plugin( $probe )
			? esc_html__( 'The job page layout setting does not control the open-positions page, so changing it will not help. Vakanssi\'s own template draws that page here, so look for another plugin adding output to it.', 'vakanssi' )
			: esc_html__( 'The job page layout setting does not control the open-positions page, so changing it will not help. Your theme or page builder draws that page, so check its template for it.', 'vakanssi' );
	}
}
