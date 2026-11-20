<?php
/**
 * Templated mailer.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Email;

use Vakanssi\Database\Repositories\EmailRepository;
use Vakanssi\Security\Sanitizer;
use Vakanssi\Support\PlainText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends templated HTML emails through `wp_mail` (so it works with whatever SMTP
 * the site uses), logs every send to `vakanssi_emails`, and refuses to send the same
 * templated message twice for the same application.
 */
class Mailer {

	/**
	 * @var EmailTemplates
	 */
	private $templates;

	/**
	 * @var EmailRepository
	 */
	private $log;

	/**
	 * The transport's error text from the last dispatch() call, if wp_mail reported one.
	 *
	 * @var string
	 */
	private static $last_failure = '';

	/**
	 * Constructor.
	 *
	 * @param EmailTemplates|null  $templates Templates.
	 * @param EmailRepository|null $log       Email log repository.
	 */
	public function __construct( ?EmailTemplates $templates = null, ?EmailRepository $log = null ) {
		$this->templates = $templates ? $templates : new EmailTemplates();
		$this->log       = $log ? $log : new EmailRepository();
	}

	/**
	 * The once-only dedupe key of a templated send to one application.
	 *
	 * One definition, because two writers put it on a log row: {@see send()}
	 * when it claims a send, and {@see Notifications::log_sample_send()} when
	 * sample content records a send that never happened. Both must write the
	 * same key, or the duplicate guard would not recognise a sample row and a
	 * later automatic send of the same template would go out a second time.
	 *
	 * @param int    $application_id Application id.
	 * @param string $key            Template id.
	 * @return string
	 */
	public static function dedupe_key( $application_id, $key ) {
		return sprintf( 'app:%d:tpl:%s', (int) $application_id, (string) $key );
	}

	/**
	 * Send a templated message.
	 *
	 * Claims the send before attempting delivery: the log row is INSERTed with
	 * a deterministic `dedupe_key` (`app:{id}:tpl:{template}`) and status
	 * `sending` BEFORE `wp_mail()` is called. Two concurrent requests for the
	 * same application+template both race to INSERT that key; the UNIQUE index
	 * on `emails.dedupe_key` lets exactly one of them win — the loser's
	 * `insert()` returns 0 and this method returns false without sending. That
	 * is the real duplicate guard; the `already_sent()` check below is only a
	 * cheap fast path that skips building the message for the common,
	 * non-racing case of a message that has already gone out.
	 *
	 * @param string                $key            Template id.
	 * @param string                $to             Recipient email.
	 * @param array<string, string> $context        Merge context.
	 * @param int                   $application_id Application id (0 = not application-bound).
	 * @param bool                  $force          Send even when the template's automatic-send
	 *                                              flag is off (an explicit user request, e.g.
	 *                                              "Send email & move"). Recipient validation,
	 *                                              dedup, and logging still apply.
	 * @param bool                  $allow_resend   Bypass the once-only dedup guard for an
	 *                                              explicit recruiter resend. The logged row
	 *                                              gets no dedupe_key, so resends never claim
	 *                                              (or get blocked by) the automatic-send slot.
	 * @return bool Whether the message was sent.
	 */
	public function send( $key, $to, array $context, $application_id = 0, $force = false, $allow_resend = false ) {
		// Turning the Email module off has to stop mail leaving, not just hide
		// the settings screen. Other modules (Interviews, and any other
		// module that mails) construct this class directly
		// rather than going through EmailModule::boot(), so gating the module's
		// own registrations left every one of those paths mailing candidates
		// and staff from a feature the owner had switched off. $force does NOT
		// bypass this: it exists to override a template's automatic-send flag,
		// which is a setting inside a running module, not the module itself.
		if ( ! self::sending_enabled() ) {
			return false;
		}

		if ( ! is_email( $to ) || ( ! $force && ! $this->templates->is_enabled( $key ) ) ) {
			return false;
		}

		// $force bypasses the *enabled* check, not the existence of a template.
		// Without this, a key with no template (a log label naming a message
		// rendered elsewhere rather than a template here) resolved subject and
		// body to '' and put a genuinely
		// blank email on the wire — logged as "sent", with no error surfaced.
		if ( null === $this->templates->get( $key ) ) {
			return false;
		}

		// A deterministic key per (application, template) — null for resends
		// and application-less sends, which are allowed to happen any number
		// of times (MySQL permits multiple NULLs in a UNIQUE index).
		$dedupe_key = ( ! $allow_resend && $application_id > 0 )
			? self::dedupe_key( $application_id, $key )
			: null;

		// Don't re-send the same templated message for the same application —
		// unless this is an explicit resend (a recruiter re-sending a failed or
		// lost email), which deliberately bypasses the once-only dedup guard.
		if ( ! $allow_resend && $application_id > 0 && $this->log->already_sent( $application_id, $key ) ) {
			return false;
		}

		if ( null !== $dedupe_key ) {
			// Self-heal: a request that crashed between claiming the row and
			// marking it sent/failed would otherwise block this key forever.
			$this->log->release_stale_sending( $dedupe_key, 300 );
		}

		// Rendered in the SITE's language, not the acting user's. Covers all four
		// shipped templates and every resend of one; the paths that arrive here
		// with a pre-rendered body pin it around their own rendering instead.
		// See {@see in_site_locale()} for why.
		list( $subject, $body ) = self::in_site_locale(
			function () use ( $key, $context ) {
				return array(
					$this->templates->subject( $key, $context ),
					$this->templates->body( $key, $context ),
				);
			}
		);

		/**
		 * Filters the recipient, subject, and body immediately before an
		 * email is logged (claimed) and sent.
		 *
		 * Returning a falsy value, or an array whose `to` is empty/invalid,
		 * ABORTS the send entirely: no claim row is written and `wp_mail()`
		 * is never called. Otherwise the (possibly filtered) `to`/`subject`/
		 * `body` are used for BOTH the claim row and `wp_mail()`.
		 *
		 * The once-only dedupe identity above is fixed to the ORIGINAL
		 * recipient, computed before this filter runs: dedupe identity is
		 * the intended recipient, so a callback rerouting delivery (e.g. to
		 * a BCC/logging address) does not change what counts as
		 * "already sent" for this application + template.
		 *
		 * @since 0.32.0
		 *
		 * @param array{to:string,subject:string,body:string} $args           Send arguments.
		 * @param string                                       $key            Template id.
		 * @param array<string, string>                        $context        Merge context.
		 * @param int                                           $application_id Application id
		 *                                                                      (0 = not application-bound).
		 */
		$args = apply_filters(
			'vakanssi/email/send_args',
			array(
				'to'      => $to,
				'subject' => $subject,
				'body'    => $body,
			),
			$key,
			$context,
			$application_id
		);

		if ( empty( $args ) || ! is_array( $args ) || empty( $args['to'] ) || ! is_email( $args['to'] ) ) {
			return false;
		}
		// The printed parts, checked where the filter returns: a subject or
		// body a callback broke keeps the one it had (FilteredString::each()).
		$before = array(
			'subject' => $subject,
			'body'    => $body,
		);
		$args   = array_merge( $args, \Vakanssi\Support\FilteredString::each( 'vakanssi/email/send_args', array_intersect_key( $args, $before ), $before ) );

		// Decoded once: the row logs the plain-text subject, and dispatch() turns
		// the same raw subject into the same plain text on the way out.
		$to          = (string) $args['to'];
		$raw_subject = isset( $args['subject'] ) ? (string) $args['subject'] : '';
		$subject     = self::plain_subject( $raw_subject );
		$body        = isset( $args['body'] ) ? (string) $args['body'] : '';

		// Claim the send BEFORE calling wp_mail(). See the method docblock for
		// why this INSERT — not the already_sent() check above — is what
		// actually makes a concurrent duplicate impossible.
		$email_id = $this->log->claim(
			array(
				'application_id' => (int) $application_id,
				'template'       => $key,
				'dedupe_key'     => $dedupe_key,
				'recipient'      => $to,
				'subject'        => $subject,
				'status'         => 'sending',
			)
		);

		if ( 0 === $email_id ) {
			// Lost the claim race (or the insert failed outright) — don't send
			// an email we can't log, and don't duplicate whoever holds the claim.
			return false;
		}

		$ok = self::dispatch( $to, $raw_subject, $body );

		$update = array(
			'status'  => $ok ? 'sent' : 'failed',
			'error'   => $ok ? null : self::failure_text(),
			'sent_at' => $ok ? current_time( 'mysql', true ) : null,
		);
		if ( ! $ok ) {
			// Free the claim so a retry (the next automatic trigger, or a
			// manual resend) can take the slot. A successful send keeps its
			// dedupe_key forever — that's the permanent once-only guarantee.
			$update['dedupe_key'] = null;
		}
		$this->log->update( $email_id, $update );

		if ( ! $ok ) {
			/**
			 * Fires when an email send attempt fails (`wp_mail()` returned
			 * false). Fires AFTER the log row is updated to `failed` and its
			 * claim released, so a callback reading the log sees the final
			 * state, not the transient `sending` claim.
			 *
			 * @since 0.32.0
			 *
			 * @param string $key            Template id (or, for
			 *                                {@see send_message()}, its
			 *                                `$template` argument).
			 * @param string $to             Recipient actually attempted
			 *                                (post-`vakanssi/email/send_args`).
			 * @param string $error          Error string logged for this failure.
			 * @param int    $application_id Application id.
			 */
			do_action( 'vakanssi/email/failed', $key, $to, (string) $update['error'], (int) $application_id );
		}

		/**
		 * Fires after a templated email send is attempted.
		 *
		 * @param string $key            Template id.
		 * @param string $to             Recipient.
		 * @param bool   $ok             Whether wp_mail succeeded.
		 * @param int    $application_id Application id.
		 */
		do_action( 'vakanssi/email/sent', $key, $to, $ok, (int) $application_id );

		return (bool) $ok;
	}

	/**
	 * Send a pre-rendered (non-template) message and log it.
	 *
	 * Used for ad-hoc recruiter-to-candidate messages: the subject/body are
	 * already rendered (merge tags applied, body wrapped in the branded shell),
	 * so there's no template lookup, no is_enabled gate, and no dedup — each
	 * message is unique.
	 *
	 * It is also the shared outbound path for the modules that used to call
	 * `wp_mail()` themselves, Interviews among them. They had one thing this
	 * did not, an `.ics` calendar part, so they each kept a
	 * near-identical private copy of "send a Vakanssi email and log it" instead.
	 * That duplication is why `vakanssi/email/send_args`, `vakanssi/email/sent`
	 * and `vakanssi/email/failed` covered two of the six senders while claiming
	 * to cover all logged mail, and why the plain-text alternative had to be
	 * added in four places. `$options` is what lets them share this one.
	 *
	 * @param string               $to             Recipient email.
	 * @param string               $subject        Rendered subject.
	 * @param string               $body           Rendered HTML body.
	 * @param int                  $application_id Application id (for the log + timeline).
	 * @param string               $template       Log key (default 'custom'). '' logs nothing.
	 * @param array<string, mixed> $options        Transport options, see {@see dispatch()}:
	 *                                              `reply_to` and `ics`.
	 * @return bool
	 */
	public function send_message( $to, $subject, $body, $application_id = 0, $template = 'custom', array $options = array() ) {
		// See send(): the module gate belongs on every path out of this class,
		// not only the templated one.
		if ( ! self::sending_enabled() ) {
			return false;
		}

		if ( ! is_email( $to ) ) {
			return false;
		}

		/**
		 * This filter is documented in {@see send()}. Context is always
		 * empty here (no template merge context).
		 *
		 * @since 0.32.0
		 */
		$args = apply_filters(
			'vakanssi/email/send_args',
			array(
				'to'      => $to,
				'subject' => $subject,
				'body'    => $body,
			),
			(string) $template,
			array(),
			$application_id
		);

		if ( empty( $args ) || ! is_array( $args ) || empty( $args['to'] ) || ! is_email( $args['to'] ) ) {
			return false;
		}
		// The printed parts, checked where the filter returns: a subject or
		// body a callback broke keeps the one it had (FilteredString::each()).
		$before = array(
			'subject' => $subject,
			'body'    => $body,
		);
		$args   = array_merge( $args, \Vakanssi\Support\FilteredString::each( 'vakanssi/email/send_args', array_intersect_key( $args, $before ), $before ) );

		// Decoded once: the row logs the plain-text subject, and dispatch() turns
		// the same raw subject into the same plain text on the way out.
		$to          = (string) $args['to'];
		$raw_subject = isset( $args['subject'] ) ? (string) $args['subject'] : '';
		$subject     = self::plain_subject( $raw_subject );
		$body        = isset( $args['body'] ) ? (string) $args['body'] : '';

		$ok = self::dispatch( $to, $raw_subject, $body, $options );

		// Guarded so the row cannot outlive its application. The recipient
		// address and subject are candidate PII, and a row whose application_id
		// no longer resolves is invisible to GDPR erasure and the retention
		// purge alike — both walk live applications. The send path checks the
		// application exists before composing, but a hard delete committing in
		// between left exactly this row behind in every measured race.
		//
		// An empty `$template` means "send but do not log", which is what the
		// module senders' own `$template = ''` default meant before they moved
		// here. No current caller relies on it; it is kept so a future one
		// cannot log a row under an empty label that no reader classifies.
		if ( '' !== (string) $template ) {
			$this->log->insert_if_application_exists(
				array(
					'application_id' => (int) $application_id,
					'template'       => (string) $template,
					'recipient'      => $to,
					'subject'        => $subject,
					'status'         => $ok ? 'sent' : 'failed',
					'error'          => $ok ? null : self::failure_text(),
					'sent_at'        => $ok ? current_time( 'mysql', true ) : null,
				)
			);
		}

		if ( ! $ok ) {
			/**
			 * This action is documented in {@see send()}.
			 *
			 * @since 0.32.0
			 */
			do_action( 'vakanssi/email/failed', (string) $template, $to, self::failure_text(), (int) $application_id );
		}

		/** This action documented in {@see send()}. */
		do_action( 'vakanssi/email/sent', (string) $template, $to, $ok, (int) $application_id );

		return (bool) $ok;
	}

	/**
	 * Whether the Email module is active, i.e. whether this plugin may send
	 * mail at all right now.
	 *
	 * Exposed as a static so read-only callers that only want to say "an email
	 * will/won't go out" ({@see EmailTemplates::is_enabled()}, the bulk-move
	 * confirmations) can ask the same question without constructing a mailer.
	 *
	 * @return bool
	 */
	public static function sending_enabled() {
		return function_exists( 'vakanssi_module_active' )
			? vakanssi_module_active( 'email' )
			: true;
	}

	/**
	 * Default wall-clock seconds a shutdown flush may spend delivering mail
	 * before it stops and records what is left.
	 *
	 * Comfortably under the `request_terminate_timeout` a typical PHP-FPM pool
	 * runs (30 to 60 seconds), which is the thing that actually kills a flush.
	 * `max_execution_time` is not: on Unix it counts CPU time, and a flush spends
	 * its life blocked on an SMTP socket, so a batch can sail past it and still
	 * be killed by the pool.
	 */
	const FLUSH_BUDGET = 20;

	/**
	 * The wall-clock moment a shutdown flush should stop sending.
	 *
	 * A deferred flush runs after `fastcgi_finish_request()`, so nobody is
	 * waiting on it and nobody sees it die. Bulk-moving fifty candidates queues
	 * fifty sends into one shutdown; if the pool kills the worker at message
	 * twenty, the other thirty are never sent, never logged, and never surfaced.
	 * The admin is told "50 moved" and Site Health reports no failures, because a
	 * message that was never attempted leaves no row.
	 *
	 * Stopping early is not a fix for slow mail. It is what makes the shortfall
	 * VISIBLE: the caller records what it did not send, which is strictly better
	 * than being killed silently partway through the same list.
	 *
	 * @return float Unix timestamp with microseconds.
	 */
	public static function flush_deadline() {
		/**
		 * Filters how long a deferred email flush may keep sending, in seconds.
		 *
		 * Raise it on a host with a generous `request_terminate_timeout` and a
		 * slow mail provider; lower it if flushes are being killed. A value of 0
		 * or less removes the limit, which restores the old behaviour of sending
		 * until the process is killed.
		 *
		 * @since 0.33.41
		 *
		 * @param int $seconds Wall-clock seconds. Default 20.
		 */
		$budget = (int) apply_filters( 'vakanssi/email/flush_budget', self::FLUSH_BUDGET );

		return $budget > 0 ? microtime( true ) + $budget : INF;
	}

	/**
	 * Run a render-and-send in the SITE's language, then put the request's own
	 * language back.
	 *
	 * ## The defect this closes
	 *
	 * Nothing here ever called `switch_to_locale()`, so every email was composed
	 * in whatever locale the triggering REQUEST happened to be in. In wp-admin
	 * that is `determine_locale()`, which returns the acting user's profile
	 * language. So a recruiter whose WordPress profile is set to Hebrew, moving a
	 * candidate to Rejected on an English site with an English careers page, sent
	 * that candidate a Hebrew rejection, right-to-left wrapper and all. The same
	 * candidate's confirmation had arrived in English, because that one was
	 * rendered from their own front-end POST, which has no user locale.
	 *
	 * The language of a candidate's email is not a property of whoever clicked.
	 *
	 * ## Why the site locale, for staff mail too
	 *
	 * A candidate applied through a page in the site's language, so that is the
	 * language they are owed. Team mail (the recruiter notification, assignment
	 * and mention notices) could arguably follow each recipient's own profile
	 * instead, and that would be a real improvement, but it is a different
	 * feature. What matters here is that mail stops varying by accident: today's
	 * behaviour for team mail is "whatever language the person who clicked
	 * happens to use", which is nobody's answer. The site locale is at worst
	 * neutral and always deterministic.
	 *
	 * This is not multilingual support and does not change that decision: it
	 * pins one language rather than choosing between several.
	 *
	 * ## Mechanics
	 *
	 * `get_locale()` is the site locale (it reads `WPLANG`); `determine_locale()`
	 * is what is actually loaded, which in admin is the user's. The switch is
	 * skipped when they already agree, and the restore runs only when this call
	 * is the one that pushed a frame, so it can never pop somebody else's. It is
	 * in a `finally`, which is safe here because nothing inside a send calls
	 * `exit()` (a `finally` around a redirect would not run, as the CSV
	 * importer's batch lock found out).
	 *
	 * ## What `restore_previous_locale()` restores to
	 *
	 * With an empty stack it returns to `WP_Locale_Switcher::$original_locale`,
	 * captured when the switcher was CONSTRUCTED in `wp-settings.php`, not to
	 * whatever was in force when we switched. In a real authenticated admin
	 * request those are the same thing, because the switcher is built after the
	 * auth cookie has resolved the user. `LocaleRestorationTest` pins exactly
	 * that, and pins it by reading a TRANSLATED STRING: `determine_locale()`
	 * keeps answering from the user's profile whichever catalog is actually
	 * loaded, so a broken restore is invisible to the obvious check.
	 *
	 * If something did change the effective locale after the switcher was built,
	 * the restore would reload the construction-time catalog instead. There is
	 * deliberately no correction for that, because there is nothing to correct it
	 * with: `switch_to_locale()` no-ops when asked for the locale
	 * `determine_locale()` already claims, so a "put it back" branch would read
	 * as working while doing nothing, and a guard that cannot fire is worse than
	 * none.
	 *
	 * @param callable $callback Renders and sends. Its return value is returned.
	 * @return mixed Whatever $callback returns.
	 */
	public static function in_site_locale( callable $callback ) {
		if ( ! function_exists( 'switch_to_locale' ) ) {
			return $callback();
		}

		$site = get_locale();

		if ( determine_locale() === $site ) {
			return $callback();
		}

		$switched = switch_to_locale( $site );

		try {
			return $callback();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * A subject line as the plain text an inbox shows.
	 *
	 * Subjects are assembled from WordPress titles, and get_the_title() returns
	 * HTML entities (an apostrophe becomes &#8217;), which a mail client prints
	 * literally. Decoded here, and every ASCII control character (line breaks,
	 * tabs, form feeds and the rest) folded into one space, since a subject is a single
	 * line of text. Applied exactly once to each subject, so what is logged
	 * and what is sent are the same: send() and send_message() log
	 * plain_subject( $raw ) and hand $raw to dispatch(), which decodes it.
	 *
	 * @param string $subject Subject as built.
	 * @return string
	 */
	public static function plain_subject( $subject ) {
		$subject = PlainText::from_html( $subject );

		return trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $subject ) );
	}

	/**
	 * Put one message on the wire. The single transport point for every Vakanssi
	 * email, whatever composed it.
	 *
	 * Everything above this method decides WHETHER and WHAT to send, and logs the
	 * result. This decides how the message reaches the MTA, which is the part
	 * that was reimplemented in four places: `Mailer::send()`,
	 * `Mailer::send_message()`, and near-identical private copies in the modules
	 * that mail with a calendar part or on their own. Every
	 * property of an outgoing message therefore had to be added five times or be
	 * silently missing from four senders, which is exactly what happened to the
	 * plain-text alternative below.
	 *
	 * Two things every message gets here:
	 *
	 * - **A plain-text alternative.** Vakanssi mail was single-part `text/html`,
	 *   which spam filters score against (SpamAssassin's `MIME_HTML_ONLY`) and
	 *   which degrades badly in text-only clients. `wp_mail()` hard-resets
	 *   `AltBody` to '' before firing `phpmailer_init`, so it has to be set from
	 *   inside this hook; PHPMailer then emits `multipart/alternative`.
	 * - **The `.ics` calendar part, when one is supplied.** PHPMailer only emits
	 *   the `text/calendar` part for `alt*` message types, and those need a
	 *   non-empty AltBody. That coupling is why the invite senders grew this hook
	 *   first: without the plain-text part the invite went out as bare
	 *   `text/html`, the candidate got mail with no calendar event, and the send
	 *   still reported success.
	 *
	 * @param string               $to      Recipient email.
	 * @param string               $subject Subject line.
	 * @param string               $body    HTML body.
	 * @param array<string, mixed> $options `reply_to` (defaults to the configured
	 *                                      Reply-To) and `ics` (an iCalendar
	 *                                      document; '' attaches nothing).
	 * @return bool Whether wp_mail() accepted the message.
	 */
	public static function dispatch( $to, $subject, $body, array $options = array() ) {
		// PHP 8's mail() throws ValueError if any of these contain a NUL byte.
		// A stored candidate name is interpolated into the body, so this is the
		// last gate before the message leaves, including for a row saved before
		// intake started stripping NULs.
		// plain_subject() folds a NUL like every other control character, the
		// same way the logged copy was folded, so logged and sent stay equal.
		$to       = Sanitizer::without_null_bytes( $to );
		$subject  = self::plain_subject( $subject );
		$body     = Sanitizer::without_null_bytes( $body );
		$reply_to = Sanitizer::without_null_bytes( isset( $options['reply_to'] ) ? (string) $options['reply_to'] : '' );
		$ics      = Sanitizer::without_null_bytes( isset( $options['ics'] ) ? (string) $options['ics'] : '' );
		$headers  = array_map(
			static function ( $header ) {
				return Sanitizer::without_null_bytes( $header );
			},
			self::build_headers( $reply_to )
		);

		$inject = static function ( $phpmailer ) use ( $ics, $body, $subject ) {
			// Assigned unconditionally, including the empty string. WordPress
			// reuses ONE global $phpmailer for every wp_mail() in a request, and
			// its clearAllRecipients()/clearAttachments()/clearCustomHeaders()
			// housekeeping does not touch `Ical` — that is a plain public
			// property, not part of PHPMailer's clear* API. So while this only
			// wrote the property when an .ics was supplied, the first message to
			// set one left it standing and every later message in the same
			// request inherited it.
			//
			// Measured on a real send: the organiser's plain "Interview
			// booked" notice, which passes ics = '', arrived carrying the
			// interviewer's calendar document, internal notes and all. Harmless
			// there (the organiser wrote those notes), but as a mechanism it
			// hands a document built for one audience to whoever is mailed next,
			// which is the shape of #202 and #203.
			//
			// Removing the hook in the `finally` below was never enough: the hook
			// stopped running, the property it wrote did not stop existing.
			//
			// This makes `$ics` authoritative for OUR message. A site hooking
			// `phpmailer_init` at a priority BELOW 10 to attach its own document
			// to Vakanssi mail would be overridden; one at a higher priority
			// still wins, which is the usual way to override us.
			$phpmailer->Ical = $ics; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's own public property Ical on the instance passed to phpmailer_init; the name is PHPMailer's, not ours.

			if ( '' === (string) $phpmailer->AltBody ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's own public property AltBody on the instance passed to phpmailer_init; the name is PHPMailer's, not ours.
				$plain = self::plain_text( $body );

				// Never leave it empty: an empty AltBody is what makes PHPMailer
				// drop the calendar part, and it would also put us back on a
				// single-part message. The subject is a poor text body but it is
				// a true one.
				$phpmailer->AltBody = '' !== $plain ? $plain : (string) $subject; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's own public property AltBody on the instance passed to phpmailer_init; the name is PHPMailer's, not ours.
			}
		};

		add_action( 'phpmailer_init', $inject );

		// Scoped to this one wp_mail() call, like the phpmailer_init hook above,
		// so a failure from another plugin's mail is never booked against ours.
		self::$last_failure = '';
		$capture            = static function ( $error ) {
			if ( is_wp_error( $error ) ) {
				self::$last_failure = trim( wp_strip_all_tags( $error->get_error_message() ) );
			}
		};
		add_action( 'wp_mail_failed', $capture );

		try {
			return (bool) wp_mail( $to, $subject, $body, $headers );
		} finally {
			remove_action( 'wp_mail_failed', $capture );
			// `finally` is safe here in a way it is not around a redirect: nothing
			// in wp_mail() calls exit(). Leaving this hook registered would put an
			// AltBody on every OTHER plugin's mail for the rest of the request.
			remove_action( 'phpmailer_init', $inject );
		}
	}

	/**
	 * What to store in the log's `error` column for the send that just failed.
	 *
	 * The transport's own reason when it reported one (for example the SMTP
	 * connection error), otherwise the generic fallback. Capped, because the
	 * column is read back into the timeline.
	 *
	 * @return string
	 */
	private static function failure_text() {
		if ( '' === self::$last_failure ) {
			return 'wp_mail returned false';
		}

		return function_exists( 'mb_substr' ) ? mb_substr( self::$last_failure, 0, 500 ) : substr( self::$last_failure, 0, 500 );
	}

	/**
	 * Render an HTML email body as the plain-text alternative.
	 *
	 * Deliberately more than `wp_strip_all_tags()`, which the invite senders used
	 * and which produced a text part reading `We&#039;ve received your
	 * application`: the HTML it is given has been through `esc_html()`, so the
	 * entities have to be decoded back. Links keep their destination, because a
	 * removed `<a>` leaves the label and throws the URL away, and the one action
	 * a recruiter notification exists for is a link.
	 *
	 * No `/u` modifier anywhere: `preg_*` with `/u` returns null on invalid UTF-8,
	 * and a candidate-supplied name is not guaranteed to be valid. `ENT_SUBSTITUTE`
	 * for the same reason, so a bad byte becomes U+FFFD instead of collapsing the
	 * whole string to ''.
	 *
	 * @param string $html HTML body.
	 * @return string Plain-text rendering, or '' when nothing survives.
	 */
	private static function plain_text( $html ) {
		$flags = ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5;

		$text = preg_replace_callback(
			'#<a\b[^>]*href=(["\'])(.*?)\1[^>]*>(.*?)</a>#is',
			static function ( $m ) use ( $flags ) {
				$url   = trim( html_entity_decode( $m[2], $flags, 'UTF-8' ) );
				$label = trim( html_entity_decode( wp_strip_all_tags( $m[3] ), $flags, 'UTF-8' ) );

				if ( '' === $url || $label === $url ) {
					return '' !== $label ? $label : $url;
				}

				return '' !== $label ? $label . ' (' . $url . ')' : $url;
			},
			(string) $html
		);

		// preg_* returns null on failure. Treat that as "no rewrite", never as
		// "no text": an empty AltBody drops the calendar part.
		if ( null === $text ) {
			$text = (string) $html;
		}

		$text = str_replace(
			array( '</p>', '</div>', '</h1>', '</h2>', '</h3>', '<br>', '<br/>', '<br />' ),
			"\n",
			$text
		);
		$text = html_entity_decode( wp_strip_all_tags( $text ), $flags, 'UTF-8' );

		// The shell's markup leaves runs of blank lines and trailing spaces.
		$text = preg_replace( "/[ \t]+(\r?\n)/", '$1', $text );
		$text = preg_replace( "/(\r?\n){3,}/", "\n\n", (string) $text );

		return trim( (string) $text );
	}

	/**
	 * The outgoing header set every Vakanssi email should carry.
	 *
	 * Shared and static because it was not shared, and the mail that skipped it
	 * was exactly the mail candidates receive at the sharpest moment: interview
	 * invitations, cancellations and interview-time links each built their own
	 * two-line header array (Content-Type plus the organiser's Reply-To) and
	 * sent no From at all. WordPress then fell back to `wordpress@<domain>`, so
	 * those messages left from a different address and display name than every
	 * other Vakanssi email, which is both confusing to the candidate and a
	 * needless SPF/DKIM/DMARC alignment risk on a domain the site owner never
	 * configured for it. Settings → Emails promises one sender identity; this
	 * is what makes that true everywhere.
	 *
	 * @param string $reply_to Address to answer to (e.g. the interview
	 *                         organiser). Falls back to the configured Reply-To,
	 *                         then to the From address.
	 * @return array<string> Header lines for wp_mail().
	 */
	public static function build_headers( $reply_to = '' ) {
		$settings = (array) get_option( EmailTemplates::OPTION, array() );

		$from_name  = ! empty( $settings['from_name'] ) ? $settings['from_name'] : get_bloginfo( 'name' );
		$from_email = ! empty( $settings['from_email'] ) && is_email( $settings['from_email'] ) ? $settings['from_email'] : get_option( 'admin_email' );

		$configured = ! empty( $settings['reply_to'] ) && is_email( $settings['reply_to'] ) ? $settings['reply_to'] : $from_email;
		$reply_to   = is_email( $reply_to ) ? $reply_to : $configured;

		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
			sprintf( 'From: %s <%s>', self::encode( $from_name ), $from_email ),
			sprintf( 'Reply-To: %s', $reply_to ),
		);

		/**
		 * Filter the outgoing email headers.
		 *
		 * @param string[] $headers Mail headers.
		 */
		return (array) apply_filters( 'vakanssi/email/headers', $headers );
	}

	/**
	 * Encode a display name for a mail header.
	 *
	 * @param string $name Display name.
	 * @return string
	 */
	private static function encode( $name ) {
		// Strip characters that could break the header; keep it simple and safe.
		return trim( str_replace( array( '<', '>', "\r", "\n", ',', "\0" ), ' ', (string) $name ) );
	}
}
