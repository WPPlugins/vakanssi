<?php
/**
 * Email templates, merge tags, and HTML wrapper.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Email;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Holds the templated messages, performs merge-tag substitution, and wraps bodies
 * in a simple branded HTML layout.
 *
 * Defaults ship in code; site owners override the subject/body/enabled flag per
 * template via Settings (the `vakanssi_email_settings` option). Supported merge tags:
 * {first_name} {last_name} {full_name} {job_title} {company} {stage} {site_name}
 * {candidate_email} {candidate_phone} — plus {application_url} and {source}, which
 * resolve ONLY in staff templates ({@see STAFF_TEMPLATES}) and render empty
 * everywhere else ({@see scrub_staff_tags()}).
 *
 * The company logo now renders automatically in the wrapper header (Settings →
 * Emails → Branding controls whether it shows). The legacy {company_logo} body
 * token is kept working but is a no-op — it is removed from bodies and subjects
 * so old saved templates don't print a stray token or a second logo.
 */
class EmailTemplates {

	const OPTION = 'vakanssi_email_settings';

	/**
	 * Templates whose recipient is staff, not the candidate. Only these resolve
	 * {@see STAFF_ONLY_TAGS}.
	 *
	 * An ALLOWLIST, deliberately: a template that nobody classified is treated
	 * as candidate-facing, so the failure mode of forgetting to update this list
	 * is a staff tag rendering empty in a staff email — visible and harmless —
	 * rather than internal data reaching a candidate.
	 */
	const STAFF_TEMPLATES = array( 'recruiter_notification' );

	/**
	 * Merge tags carrying staff-only data.
	 *
	 * `{application_url}` is a wp-admin deep link, meaningless to a candidate and
	 * an unnecessary disclosure of the site's internals. `{source}` is free text
	 * a recruiter types when adding an application by hand ("poached from Acme",
	 * "referred by Dave, lowball") — commentary ABOUT the candidate that the
	 * product treats as internal everywhere else.
	 *
	 * `{candidate_email}` and `{candidate_phone}` are deliberately NOT here:
	 * those are the recipient's own details, and echoing them back ("we'll call
	 * you on {candidate_phone}") is a legitimate thing to put in a confirmation.
	 */
	const STAFF_ONLY_TAGS = array( 'application_url', 'source' );

	/**
	 * Every merge tag the plugin itself fills, in the order the Emails screen
	 * lists them. {@see \Vakanssi\Modules\Email\Notifications::context()}
	 * and the stage-entry sender's context both declare all of these, so each one
	 * always resolves to a value or to nothing.
	 */
	const TAGS = array(
		'first_name',
		'last_name',
		'full_name',
		'job_title',
		'company',
		'stage',
		'site_name',
		'candidate_email',
		'candidate_phone',
		'application_url',
		'source',
	);

	/**
	 * A `{...}` token in template text: anything but braces and line breaks,
	 * so a key a `vakanssi/email/placeholders` callback adds in any spelling
	 * still substitutes, as it did when merge() was a plain strtr().
	 */
	const TOKEN_PATTERN = '/\{([^{}\r\n]{1,64})\}/';

	/**
	 * What counts as a merge tag NAME. Only a token shaped like this is
	 * removed when nothing fills it, so text such as `{ABC-123}` in a
	 * template is left exactly as written.
	 */
	const TAG_NAME_PATTERN = '/^[a-z][a-z0-9_]*$/i';

	/**
	 * Marks, inside merge(), where a tag printed nothing. A control character
	 * no template can contain (merge() removes any first) and no merge value
	 * ever passes through: values are substituted only after the marks are
	 * resolved.
	 */
	const GAP = "\x1A";

	/**
	 * Whether a template id addresses staff rather than the candidate.
	 *
	 * @param string $key Template id (or an ad-hoc label like `custom`).
	 * @return bool
	 */
	public static function is_staff_template( $key ) {
		return in_array( (string) $key, self::STAFF_TEMPLATES, true );
	}

	/**
	 * The three answers {@see audience()} can give.
	 */
	const AUDIENCE_CANDIDATE = 'candidate';
	const AUDIENCE_STAFF     = 'staff';
	const AUDIENCE_MIXED     = 'mixed';

	/**
	 * Email-log labels (not templates) whose recipient is staff.
	 *
	 * The second half of the {@see STAFF_TEMPLATES} allowlist, for the values
	 * that reach `vakanssi_emails.template` from producers outside this module:
	 *
	 * - `booking_confirmed_organizer`: staff mail telling the organiser that a
	 *    candidate picked an interview time.
	 * - `assignment` / `mention` / `collaboration`: mail to a teammate.
	 * - `scoping_lapse_alert`: a one-time settings warning addressed to
	 *    `admin_email`.
	 *
	 * Listed here, in a class that is always present, rather than in each
	 * owning module: a site that no longer runs a module keeps its historical
	 * rows and must still classify them correctly with the module gone.
	 */
	const STAFF_LOG_LABELS = array(
		'booking_confirmed_organizer',
		'assignment',
		'mention',
		'collaboration',
		'scoping_lapse_alert',
	);

	/**
	 * Email-log labels written ONE ROW PER RECIPIENT, so the same label names
	 * both a candidate's copy and a member of staff's.
	 *
	 * {@see \Vakanssi\Modules\Interviews\InterviewService::send_invites()} loops
	 * the attendee list (the candidate, then every interviewer) and logs a row
	 * per address under one label. The label therefore cannot answer "who was
	 * this for", and neither available default is safe: treating it as staff
	 * mails a live invite to a stale address, and treating it as candidate mails
	 * an interviewer's invitation to the candidate.
	 *
	 * So it answers MIXED and callers refuse rather than guess. The Interviews
	 * panel's own "Resend invite" replays the real message to the real attendee
	 * list, resolving each recipient live, which is the correct affordance for
	 * these rows.
	 */
	const MIXED_AUDIENCE_LOG_LABELS = array( 'interview_invite', 'interview_cancel' );

	/**
	 * Who a logged email was addressed to, by its `vakanssi_emails.template`
	 * value.
	 *
	 * An ALLOWLIST of the privileged audience, in the same shape and for the
	 * same reason as {@see STAFF_TEMPLATES}: an unclassified label is treated as
	 * candidate-facing, so forgetting to classify a new staff label sends a
	 * staff message to the candidate's own address (wrong, visible, and
	 * addressed to the person the application is about) rather than sending a
	 * candidate's message, or a live single-use link, to whatever address happened
	 * to be logged.
	 *
	 * @param string $label Logged template id or label.
	 * @return string One of the AUDIENCE_* constants.
	 */
	public static function audience( $label ) {
		$label = (string) $label;

		if ( in_array( $label, self::MIXED_AUDIENCE_LOG_LABELS, true ) ) {
			$audience = self::AUDIENCE_MIXED;
		} elseif ( self::is_staff_template( $label ) || in_array( $label, self::STAFF_LOG_LABELS, true ) ) {
			$audience = self::AUDIENCE_STAFF;
		} else {
			$audience = self::AUDIENCE_CANDIDATE;
		}

		/**
		 * Filters who a logged email was addressed to.
		 *
		 * The third member of the resend seam, alongside
		 * `vakanssi/email/resendable` and `vakanssi/email/resend_payload`:
		 * a module that logs its own label and claims it resendable should
		 * also say who it addressed, because the default for an unclassified
		 * label is `candidate` and a resend follows that answer. Return
		 * `staff` to keep resends going to the address on the logged row,
		 * or `mixed` for a label logged once per recipient, which refuses the
		 * resend instead of guessing. Internal seam, not part of the public v1
		 * contract.
		 *
		 * @param string $audience One of the AUDIENCE_* constants.
		 * @param string $label    Logged template id or label.
		 */
		$audience = (string) apply_filters( 'vakanssi/email/audience', $audience, $label );

		// An unrecognised return falls back to candidate, never to staff: the
		// fallback has to be the one that cannot turn a typo'd filter into a
		// disclosure.
		return in_array( $audience, array( self::AUDIENCE_CANDIDATE, self::AUDIENCE_STAFF, self::AUDIENCE_MIXED ), true )
			? $audience
			: self::AUDIENCE_CANDIDATE;
	}

	/**
	 * Default templates, keyed by template id.
	 *
	 * @return array<string, array{subject: string, body: string, enabled: bool}>
	 */
	public static function defaults() {
		return array(
			'confirmation'           => array(
				'enabled' => true,
				'subject' => __( 'We received your application for {job_title}', 'vakanssi' ),
				'body'    => __( "Hi {first_name},\n\nThank you for applying for {job_title} at {company}. We've received your application and our team will review it shortly.\n\nWe'll be in touch about the next steps.\n\nBest regards,\n{company}", 'vakanssi' ),
			),
			'reject'                 => array(
				'enabled' => true,
				'subject' => __( 'Update on your application for {job_title}', 'vakanssi' ),
				'body'    => __( "Hi {first_name},\n\nThank you for your interest in {job_title} at {company} and for the time you invested in applying.\n\nAfter careful consideration, we've decided not to move forward with your application at this time. We truly appreciate your interest and wish you the best in your search.\n\nWarm regards,\n{company}", 'vakanssi' ),
			),
			'offer'                  => array(
				'enabled' => false,
				'subject' => __( 'Good news about your application for {job_title}', 'vakanssi' ),
				'body'    => __( "Hi {first_name},\n\nWe're delighted to let you know that we'd like to move forward with you for {job_title} at {company}. Someone from our team will reach out shortly with the details.\n\nCongratulations, and welcome!\n\n{company}", 'vakanssi' ),
			),
			'recruiter_notification' => array(
				'enabled' => true,
				'subject' => __( 'New application: {full_name} for {job_title}', 'vakanssi' ),
				'body'    => __( "A new application has been received.\n\nCandidate: {full_name}\nEmail: {candidate_email}\nPhone: {candidate_phone}\nPosition: {job_title}\nSource: {source}", 'vakanssi' ),
			),
		);
	}

	/**
	 * Resolve a template (settings override merged over the default).
	 *
	 * @param string $key Template id.
	 * @return array{subject: string, body: string, enabled: bool}|null
	 */
	public function get( $key ) {
		$defaults = self::defaults();
		if ( ! isset( $defaults[ $key ] ) ) {
			return null;
		}

		$settings = (array) get_option( self::OPTION, array() );
		$override = isset( $settings[ $key ] ) && is_array( $settings[ $key ] ) ? $settings[ $key ] : array();

		return array(
			'enabled' => isset( $override['enabled'] ) ? (bool) $override['enabled'] : $defaults[ $key ]['enabled'],
			'subject' => isset( $override['subject'] ) && '' !== $override['subject'] ? $override['subject'] : $defaults[ $key ]['subject'],
			'body'    => isset( $override['body'] ) && '' !== $override['body'] ? $override['body'] : $defaults[ $key ]['body'],
		);
	}

	/**
	 * Whether a template is enabled, i.e. whether sending it would actually put
	 * an email on the wire.
	 *
	 * Callers use this to TELL THE USER what a click will do ("Each candidate
	 * will receive the rejection email"), so it has to answer the real
	 * question, not just read the stored per-template flag: with the Email
	 * module switched off every send is refused
	 * ({@see Mailer::sending_enabled()}) while the flag still says "on", and
	 * the bulk-move confirmation promised candidates an email that no longer
	 * left the site.
	 *
	 * @param string $key Template id.
	 * @return bool
	 */
	public function is_enabled( $key ) {
		if ( ! Mailer::sending_enabled() ) {
			return false;
		}

		$template = $this->get( $key );

		return $template ? (bool) $template['enabled'] : false;
	}

	/**
	 * The merge tags in a template that the plugin does not fill, each as
	 * `{name}`, in order of first use.
	 *
	 * The Emails screen and the stage-entry templates screen warn about these on
	 * save, because merge() leaves them out of the email. Only the plugin's own
	 * tags ({@see TAGS}) and the reserved {company_logo} are known here: a key
	 * a `vakanssi/email/placeholders` callback adds exists only while an email
	 * is being built, so the warning says another plugin may still fill it.
	 *
	 * @param string $text Template subject or body.
	 * @return array<int, string>
	 */
	public static function unknown_tags( $text ) {
		if ( ! preg_match_all( self::TOKEN_PATTERN, (string) $text, $m ) ) {
			return array();
		}

		$unknown = array();
		foreach ( $m[1] as $name ) {
			if ( 'company_logo' !== $name && ! in_array( $name, self::TAGS, true ) && 1 === preg_match( self::TAG_NAME_PATTERN, $name ) ) {
				$unknown[ '{' . $name . '}' ] = true;
			}
		}

		return array_keys( $unknown );
	}

	/**
	 * The save-time warning for a template that uses tags nothing fills.
	 *
	 * Escaped here: both callers hand it to add_settings_error(), and core's
	 * settings_errors() prints a message as HTML, while a custom automation
	 * template's name is typed by an admin.
	 *
	 * @param string             $label Template name as the screen shows it, plain text.
	 * @param array<int, string> $tags  {@see unknown_tags()}.
	 * @return string HTML-escaped text.
	 */
	public static function unknown_tags_warning( $label, array $tags ) {
		return esc_html(
			sprintf(
				/* translators: 1: email template name, e.g. "Rejection", 2: comma-separated merge tags, e.g. "{salary}, {bonus}". */
				_n(
					'Saved. The %1$s email uses %2$s, which is not a Vakanssi merge tag. Unless another plugin fills it, it is left out when the email is sent.',
					'Saved. The %1$s email uses %2$s, which are not Vakanssi merge tags. Unless another plugin fills them, they are left out when the email is sent.',
					count( $tags ),
					'vakanssi'
				),
				$label,
				implode( ', ', $tags )
			)
		);
	}

	/**
	 * Render a subject line with merge tags applied.
	 *
	 * @param string                $key     Template id.
	 * @param array<string, string> $context Merge context.
	 * @return string
	 */
	public function subject( $key, array $context ) {
		$template = $this->get( $key );

		return $template ? $this->merge( $template['subject'], $this->scrub_staff_tags( $key, $this->strip_reserved( $context ) ) ) : '';
	}

	/**
	 * Render a body as wrapped HTML with merge tags applied.
	 *
	 * @param string                $key     Template id.
	 * @param array<string, string> $context Merge context.
	 * @return string
	 */
	public function body( $key, array $context ) {
		$template = $this->get( $key );
		if ( ! $template ) {
			return '';
		}

		// The company logo lives in the wrapper header, so the reserved token is a
		// no-op in bodies: merge() strips it for every rendering path, and wrap()
		// renders the header logo. Bodies stay escaped because merge values are
		// candidate-controlled.
		$merged = $this->merge( $template['body'], $this->scrub_staff_tags( $key, $this->strip_reserved( $context ) ), true );
		$inner  = wpautop( make_clickable( esc_html( $merged ) ) );

		// The recruiter notification always gets a one-click button to the
		// applicant, appended after the (editable) body — so a template edit can
		// never strip the single action the email exists for. Gated to this
		// internal template so candidate-facing mail never links into wp-admin.
		if ( 'recruiter_notification' === $key && ! empty( $context['application_url'] ) ) {
			$inner .= $this->button( (string) $context['application_url'], __( 'Review application', 'vakanssi' ) );
		}

		return $this->wrap( $inner, $context );
	}

	/**
	 * The staff mail CTA button (inline-styled anchor): the recruiter
	 * notification's "Review application". Fixed brand teal, because staff
	 * mail is the plugin's own voice, not the employer's.
	 *
	 * 44 px tall (14 px text, line-height 1, 15 px padding above and below), the
	 * smallest comfortable tap target on a phone.
	 *
	 * @param string $url   Destination URL.
	 * @param string $label Button label.
	 * @return string
	 */
	private function button( $url, $label ) {
		return $this->button_html( $url, $label, \Vakanssi\Core\Branding::DEFAULT_ACCENT );
	}

	/**
	 * The candidate mail CTA button: the same 44 px button, filled with the
	 * site's brand accent, the one color every candidate touchpoint uses.
	 *
	 * The fill is the `accent` role of {@see \Vakanssi\Core\Branding::palette()}:
	 * the accent darkened along its own hue until it clears 4.5:1 against
	 * white, the same value the careers pages put behind white button text, so
	 * a pale brand color still gets legible white text.
	 *
	 * @param string $url   Destination URL.
	 * @param string $label Button label.
	 * @return string
	 */
	public function candidate_button( $url, $label ) {
		$palette = \Vakanssi\Core\Branding::palette( \Vakanssi\Core\Branding::accent() );

		return $this->button_html( $url, $label, $palette['accent'] );
	}

	/**
	 * The shared button markup.
	 *
	 * @param string $url   Destination URL.
	 * @param string $label Button label.
	 * @param string $fill  Background hex, already safe behind white text.
	 * @return string
	 */
	private function button_html( $url, $label, $fill ) {
		return '<p style="margin:24px 0 4px"><a href="' . esc_url( $url ) . '" '
			. 'style="display:inline-block;background:' . esc_attr( $fill ) . ';color:#ffffff;text-decoration:none;'
			. 'font-weight:600;font-size:14px;line-height:1;padding:15px 24px;border-radius:8px">'
			. esc_html( $label ) . '</a></p>';
	}

	/**
	 * Render an ad-hoc (non-template) subject line — merge tags applied.
	 *
	 * @param string                $subject        Raw subject.
	 * @param array<string, string> $context        Merge context.
	 * @param bool                  $remove_unknown Leave out a tag-shaped token
	 *                                              no tag fills, as the templated
	 *                                              mail does. Pass true for text
	 *                                              saved on a settings screen (the
	 *                                              custom automation templates),
	 *                                              which warns about such tokens
	 *                                              when it is saved. Left false,
	 *                                              the default, for a message a
	 *                                              recruiter writes in the drawer
	 *                                              and sends at once: there is no
	 *                                              save step to warn at, and a
	 *                                              `{WELCOME2026}` there is their
	 *                                              own text, sent as typed.
	 * @return string
	 */
	public function render_custom_subject( $subject, array $context, $remove_unknown = false ) {
		// Ad-hoc messages are composed by staff but ADDRESSED to the candidate,
		// so they are scrubbed like any candidate-facing template.
		return $this->merge( (string) $subject, $this->scrub_staff_tags( 'custom', $this->strip_reserved( $context ) ), false, ! $remove_unknown );
	}

	/**
	 * Render an ad-hoc (non-template) body into the branded HTML shell — merge
	 * tags applied, body escaped (recruiter-authored but wrapped identically to
	 * templated mail).
	 *
	 * @param string                $body           Raw plain-text body.
	 * @param array<string, string> $context        Merge context.
	 * @param bool                  $remove_unknown See {@see render_custom_subject()}.
	 * @return string
	 */
	public function render_custom_body( $body, array $context, $remove_unknown = false ) {
		$merged = $this->merge( (string) $body, $this->scrub_staff_tags( 'custom', $this->strip_reserved( $context ) ), true, ! $remove_unknown );

		return $this->wrap( wpautop( make_clickable( esc_html( $merged ) ) ), $context );
	}

	/**
	 * Replace merge tags in a string.
	 *
	 * Every rendering path funnels through here (templated, ad-hoc and the
	 * custom-automation mail), which is why the rules live here and not in
	 * each caller:
	 *
	 * 1. A tag the context holds is replaced by its value.
	 * 2. A tag whose value is empty, the reserved {company_logo} (the logo
	 *    renders in the wrapper header, so the token is a no-op), and an
	 *    identifier-shaped tag the context does not hold at all print
	 *    nothing. That last one used to be mailed as literal braces: a typo,
	 *    or a tag from another product (`{salary}`), reached the candidate as
	 *    written. With `$keep_unknown` (the ad-hoc renderers' default, for a
	 *    message typed in the drawer and sent at once) such a token is left as
	 *    typed instead. Text in braces that
	 *    is not a tag name (`{ABC-123}`) is always left alone.
	 * 3. A tag that prints nothing takes its surrounding space with it, so
	 *    "Hi {first_name} {last_name}," with no last name reads "Hi Ada,", not
	 *    "Hi Ada ,".
	 * 4. With `$drop_lines` (bodies, never subjects), a line that held such a
	 *    tag is dropped with its line break only when it is left with nothing:
	 *    blank, or exactly a label, a colon and the tags that printed nothing
	 *    ("Phone: {candidate_phone}" for a candidate with no phone). Any other
	 *    line keeps its words, even one ending in a colon ("We will call you on
	 *    {candidate_phone}. Please have ready:"). A line that never held a tag
	 *    is never touched.
	 *
	 * The tags are resolved on the TEMPLATE text before any value is
	 * substituted, and the substitution (`strtr()`) does not rescan what it
	 * inserted. So a candidate value that happens to contain braces, or the
	 * {company_logo} token ({@see strip_reserved()} removes it from values
	 * anyway), is printed exactly as given and never treated as a tag. This
	 * all runs before the caller's esc_html() and `wpautop()`.
	 *
	 * @param string                $text         Source text.
	 * @param array<string, string> $context      Merge context.
	 * @param bool                  $drop_lines   Whether to drop lines left as a bare label.
	 * @param bool                  $keep_unknown Whether a token no tag fills stays as typed.
	 * @return string
	 */
	private function merge( $text, array $context, $drop_lines = false, $keep_unknown = false ) {
		$text = str_replace( self::GAP, '', (string) $text );
		// A second line of defence: the senders check the context where
		// `vakanssi/email/placeholders` returns (FilteredString::each()), so
		// a value reaching here that still is not text came from another
		// caller, and merges as nothing rather than "Array".
		foreach ( $context as $tag => $value ) {
			$context[ $tag ] = \Vakanssi\Support\FilteredString::of( 'vakanssi/email/placeholders', $value, '' );
		}

		$marked = preg_replace_callback(
			self::TOKEN_PATTERN,
			static function ( $m ) use ( $context, $keep_unknown ) {
				$name = $m[1];
				if ( 'company_logo' === $name ) {
					return self::GAP;
				}
				if ( array_key_exists( $name, $context ) ) {
					return '' === (string) $context[ $name ] ? self::GAP : $m[0];
				}

				return ! $keep_unknown && 1 === preg_match( self::TAG_NAME_PATTERN, $name ) ? self::GAP : $m[0];
			},
			$text
		);
		if ( ! is_string( $marked ) ) {
			$marked = $text;
		}

		if ( false !== strpos( $marked, self::GAP ) ) {
			$marked = $this->close_gaps( $marked, (bool) $drop_lines );
		}

		$replacements = array();
		foreach ( $context as $tag => $value ) {
			$replacements[ '{' . $tag . '}' ] = (string) $value;
		}

		return strtr( $marked, $replacements );
	}

	/**
	 * Resolve the gaps merge() marked: rules 3 and 4 there.
	 *
	 * @param string $text       Template text with GAP marks.
	 * @param bool   $drop_lines Whether to drop lines left as a bare label.
	 * @return string
	 */
	private function close_gaps( $text, $drop_lines ) {
		$parts = preg_split( '/(\r\n|\n|\r)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return str_replace( self::GAP, '', $text );
		}

		$out   = '';
		$count = count( $parts );
		for ( $i = 0; $i < $count; $i += 2 ) {
			$line = $parts[ $i ];
			$eol  = isset( $parts[ $i + 1 ] ) ? $parts[ $i + 1 ] : '';

			if ( false === strpos( $line, self::GAP ) ) {
				$out .= $line . $eol;
				continue;
			}

			// Judged on the line as written, before its gaps close: only a bare
			// "Label: {tag}" whose tags all printed nothing counts as empty.
			$bare_label = $drop_lines && $this->is_bare_label( $line );

			// One mark per run of gaps, swallowing the spaces around it (a
			// no-break space counts as one).
			$line = (string) preg_replace( '/(?:[ \t]|\xC2\xA0)*(?:' . self::GAP . '(?:[ \t]|\xC2\xA0)*)+/', self::GAP, $line );
			// At either end of the line, after an opening bracket or before
			// punctuation, the gap leaves nothing; between two words, one space.
			$line = (string) preg_replace( '/^' . self::GAP . '|' . self::GAP . '$|(?<=[(\[])' . self::GAP . '|' . self::GAP . '(?=[,.;:!?)\]])/', '', $line );
			$line = str_replace( self::GAP, ' ', $line );

			if ( $bare_label || ( $drop_lines && '' === trim( str_replace( "\xC2\xA0", ' ', $line ) ) ) ) {
				continue;
			}

			$out .= $line . $eol;
		}

		return $out;
	}

	/**
	 * Whether a line, as written, is exactly a label, a colon and tags that
	 * all printed nothing: "Phone: {candidate_phone}" for a candidate with no
	 * phone.
	 *
	 * The label is at most 40 characters (characters, not bytes, so Hebrew
	 * and Arabic labels get the same room). It holds no colon, no tag that
	 * printed something, and no sentence punctuation (`, ; ! ?`, or a full
	 * stop anywhere but directly before the colon: "Tel.:" is a label,
	 * "Visit acme.com to confirm:" and "Pay band 2.5 applies from:" are not).
	 * A tag in the label that printed nothing counts as part of it ("{last_name}
	 * phone: {candidate_phone}" with both empty). A no-break space counts as
	 * a space. So a sentence ending in a colon and an empty tag ("Before your
	 * interview, please bring: {x}", "Questions? Call: {x}") is never one and
	 * keeps its words.
	 *
	 * @param string $line One line of template text with GAP marks, unresolved.
	 * @return bool
	 */
	private function is_bare_label( $line ) {
		// ':' or the full-width '：' (U+FF1A) used by CJK text. With /u an
		// invalid-UTF-8 line fails to match, so it is kept rather than dropped.
		return 1 === preg_match(
			'/^[ \t\x{00A0}]*(?:[^:{}\r\n.,;!?]|\.(?=[:\x{FF1A}])){1,40}[:\x{FF1A}][ \t\x{00A0}]*(?:' . self::GAP . '[ \t\x{00A0}]*)+$/u',
			$line
		);
	}

	/**
	 * Remove the reserved {company_logo} token from merge VALUES.
	 *
	 * Merge values are candidate-controlled; leaving the literal token inside a
	 * value would let an applicant smuggle it past esc_html() (curly braces are
	 * not HTML-special) into the post-escape substitution in body(). The token
	 * is reserved for template authors, so it is deleted from data values.
	 *
	 * @param array<string, string> $context Merge context.
	 * @return array<string, string>
	 */
	private function strip_reserved( array $context ) {
		foreach ( $context as $key => $value ) {
			// A second line of defence, as in merge(): the context was checked
			// where `vakanssi/email/placeholders` returned.
			$value           = \Vakanssi\Support\FilteredString::of( 'vakanssi/email/placeholders', $value, '' );
			$context[ $key ] = str_replace( '{company_logo}', '', $value );
		}

		return $context;
	}

	/**
	 * Blank the staff-only merge values unless this template addresses staff.
	 *
	 * The senders build ONE merge context and reuse it for both audiences —
	 * `Notifications::on_created()` does it by design (same application, two
	 * messages), and `resend()` re-adds the recruiter values for every template
	 * it rebuilds. That is fine as long as the RENDERER knows who is reading.
	 * Before this, nothing stopped a staff value resolving in a candidate's
	 * email; it merely happened that no default body referenced one, and bodies
	 * are site-editable.
	 *
	 * The tags are blanked rather than left as literals, so an edited body line
	 * "Source: {source}" is dropped by merge() instead of printing the tag.
	 *
	 * @param string                $key     Template id.
	 * @param array<string, string> $context Merge context.
	 * @return array<string, string>
	 */
	private function scrub_staff_tags( $key, array $context ) {
		if ( self::is_staff_template( $key ) ) {
			return $context;
		}

		foreach ( self::STAFF_ONLY_TAGS as $tag ) {
			if ( array_key_exists( $tag, $context ) ) {
				$context[ $tag ] = '';
			}
		}

		return $context;
	}

	/**
	 * The company-logo <img> for the email header, or '' when no usable logo is
	 * set. Kept small and restrained so a personal note doesn't read like a
	 * marketing blast; inline-styled (email clients ignore stylesheets) and the
	 * alt text mirrors the company name so it degrades to text when images are
	 * blocked (the default in most clients).
	 *
	 * @param array<string, string> $context Merge context.
	 * @return string
	 */
	private function logo_img( array $context ) {
		$logo_id = absint( vakanssi_setting( 'company_logo_id', 0 ) );
		if ( ! $logo_id ) {
			return '';
		}

		$url = wp_get_attachment_image_url( $logo_id, 'medium' );
		if ( ! $url ) {
			return '';
		}

		return '<img src="' . esc_url( $url ) . '" alt="' . esc_attr( $this->company_name( $context ) ) . '" style="max-height:40px;width:auto;display:block" />';
	}

	/**
	 * Resolve the company name: explicit context wins, then the Company setting,
	 * then the site title.
	 *
	 * @param array<string, string> $context Merge context.
	 * @return string
	 */
	private function company_name( array $context ) {
		if ( isset( $context['company'] ) && '' !== $context['company'] ) {
			return (string) $context['company'];
		}
		$name = (string) vakanssi_setting( 'company_name', '' );

		return '' !== $name ? $name : get_bloginfo( 'name' );
	}

	/**
	 * Whether the header logo is shown (Settings → Emails → Branding; default on).
	 *
	 * @return bool
	 */
	private function show_logo() {
		$settings = (array) get_option( self::OPTION, array() );

		return ! isset( $settings['show_logo'] ) || (bool) $settings['show_logo'];
	}

	/**
	 * The brand accent color used for the header rule (Settings → General →
	 * Brand color). Falls back to Body Teal for any non-hex value.
	 *
	 * @return string
	 */
	private function accent_color() {
		// One source of truth: the same accent the candidate-facing pages use, so
		// the email a candidate receives and the page they land on always match.
		return \Vakanssi\Core\Branding::accent();
	}

	/**
	 * Wrap trusted, already-built inner HTML in the branded email shell. Public
	 * entry point so the Interviews module renders candidate mail
	 * with the same header/footer as templated and ad-hoc mail.
	 *
	 * @param string                $inner_html Trusted inner HTML (built by our code).
	 * @param array<string, string> $context    Merge context (optional; company resolved when absent).
	 * @return string
	 */
	public function shell( $inner_html, array $context = array() ) {
		return $this->wrap( (string) $inner_html, $context );
	}

	/**
	 * Wrap a body in a minimal, inline-styled HTML email layout: a header with an
	 * optional small logo + company name, the body, and a quiet footer.
	 *
	 * @param string                $body_html Body HTML (already escaped/trusted).
	 * @param array<string, string> $context   Merge context.
	 * @return string
	 */
	private function wrap( $body_html, array $context = array() ) {
		$company = $this->company_name( $context );
		$accent  = $this->accent_color();
		$logo    = $this->show_logo() ? $this->logo_img( $context ) : '';

		// Mail clients drop <head> stylesheets and never inherit the admin RTL
		// sheet, so a right-to-left locale has to be declared on the wrapper
		// itself — both as a dir attribute (bidi algorithm, punctuation
		// placement) and as inline direction/text-align (Outlook and Gmail
		// honour inline styles far more reliably than the attribute alone).
		$is_rtl    = is_rtl();
		$dir_attr  = $is_rtl ? ' dir="rtl"' : '';
		$dir_style = $is_rtl ? 'direction:rtl;text-align:right;' : '';

		// The company name gets dir="auto": inside a right-to-left wrapper a
		// name ending in punctuation ("Acme Ltd.") otherwise reads ".Acme Ltd".
		$header = '<div style="padding:20px 0;border-bottom:2px solid ' . esc_attr( $accent ) . '">'
			. ( '' !== $logo ? '<div style="margin-bottom:8px">' . $logo . '</div>' : '' )
			. '<span dir="auto" style="font-size:16px;font-weight:600;color:#134e48">' . esc_html( $company ) . '</span>'
			. '</div>';

		$html = '<div' . $dir_attr . ' style="' . $dir_style . 'font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;max-width:600px;margin:0 auto;color:#134e48;line-height:1.6">'
			. $header
			. '<div style="padding:24px 0;font-size:15px">' . $body_html . '</div>'
			. '<div style="padding:16px 0;border-top:1px solid #e2e4e7;color:#787c82;font-size:12px">'
			. esc_html__( 'Sent by the hiring team.', 'vakanssi' ) . '</div></div>';

		/**
		 * Filter the wrapped HTML email markup.
		 *
		 * @param string                $html    The full HTML.
		 * @param array<string, string> $context Merge context.
		 */
		return \Vakanssi\Support\FilteredString::of( 'vakanssi/email/html', apply_filters( 'vakanssi/email/html', $html, $context ), $html );
	}
}
