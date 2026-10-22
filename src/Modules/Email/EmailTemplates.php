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
		$merged = $this->merge( $template['body'], $this->scrub_staff_tags( $key, $this->strip_reserved( $context ) ) );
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
	 * A branded, email-safe CTA button (inline-styled anchor). Uses the fixed
	 * brand teal rather than the configurable accent so white text always meets
	 * contrast, whatever accent a site picks for the header rule.
	 *
	 * @param string $url   Destination URL.
	 * @param string $label Button label.
	 * @return string
	 */
	private function button( $url, $label ) {
		return '<p style="margin:24px 0 4px"><a href="' . esc_url( $url ) . '" '
			. 'style="display:inline-block;background:#0f766e;color:#ffffff;text-decoration:none;'
			. 'font-weight:600;font-size:14px;line-height:1;padding:12px 22px;border-radius:8px">'
			. esc_html( $label ) . '</a></p>';
	}

	/**
	 * Render an ad-hoc (non-template) subject line — merge tags applied.
	 *
	 * @param string                $subject Raw subject.
	 * @param array<string, string> $context Merge context.
	 * @return string
	 */
	public function render_custom_subject( $subject, array $context ) {
		// Ad-hoc messages are composed by staff but ADDRESSED to the candidate,
		// so they are scrubbed like any candidate-facing template.
		return $this->merge( (string) $subject, $this->scrub_staff_tags( 'custom', $this->strip_reserved( $context ) ) );
	}

	/**
	 * Render an ad-hoc (non-template) body into the branded HTML shell — merge
	 * tags applied, body escaped (recruiter-authored but wrapped identically to
	 * templated mail).
	 *
	 * @param string                $body    Raw plain-text body.
	 * @param array<string, string> $context Merge context.
	 * @return string
	 */
	public function render_custom_body( $body, array $context ) {
		$merged = $this->merge( (string) $body, $this->scrub_staff_tags( 'custom', $this->strip_reserved( $context ) ) );

		return $this->wrap( wpautop( make_clickable( esc_html( $merged ) ) ), $context );
	}

	/**
	 * Replace merge tags in a string, then drop the reserved {company_logo}
	 * token the author may have left in the TEMPLATE text.
	 *
	 * The strip lives here, at the one point every rendering path funnels
	 * through, rather than in each caller. It used to sit in {@see subject()}
	 * and {@see body()} only, so the two ad-hoc paths never ran it: an
	 * {@see render_custom_body()} message (a recruiter's ad-hoc mail, or any
	 * custom template rendered through it) mailed the candidate the literal
	 * text `{company_logo}`. Anyone who copies a built-in template into the
	 * custom library, or types the token the settings screen used to advertise,
	 * hit it.
	 *
	 * It runs AFTER substitution and BEFORE the caller's `wpautop()`, which is
	 * what the old placement guaranteed and what keeps a token alone on its line
	 * from leaving an empty paragraph. It cannot be used to smuggle the token in
	 * through a merge VALUE either: {@see strip_reserved()} has already removed
	 * it from every value, and `strtr()` does not rescan what it substituted.
	 *
	 * @param string                $text    Source text.
	 * @param array<string, string> $context Merge context.
	 * @return string
	 */
	private function merge( $text, array $context ) {
		$replacements = array();
		foreach ( $context as $tag => $value ) {
			$replacements[ '{' . $tag . '}' ] = (string) $value;
		}

		return str_replace( '{company_logo}', '', strtr( $text, $replacements ) );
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
			$context[ $key ] = str_replace( '{company_logo}', '', (string) $value );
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
	 * The tags are blanked rather than left as literals, so an edited template
	 * degrades to "Source:" instead of printing "Source: {source}".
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

		$header = '<div style="padding:20px 0;border-bottom:2px solid ' . esc_attr( $accent ) . '">'
			. ( '' !== $logo ? '<div style="margin-bottom:8px">' . $logo . '</div>' : '' )
			. '<span style="font-size:16px;font-weight:600;color:#134e48">' . esc_html( $company ) . '</span>'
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
		return (string) apply_filters( 'vakanssi/email/html', $html, $context );
	}
}
