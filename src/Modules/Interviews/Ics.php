<?php
/**
 * iCalendar (RFC 5545) document builder.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Interviews;

use Vakanssi\Support\PlainText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds a single-event iCalendar document for interview invites.
 *
 * Deliberately WordPress-free (pure string math over its arguments) so it is
 * unit-testable without a WP bootstrap. Emitted as the `text/calendar` part of an
 * invite email (via PHPMailer's `Ical`), which Google/Outlook/Apple render as an
 * actionable event with accept/decline — not a file attachment. `METHOD:REQUEST`
 * invites and `METHOD:CANCEL` cancellations share a stable `UID` and an increasing
 * `SEQUENCE` so reschedules update the existing calendar entry in place.
 * `METHOD:PUBLISH` is a plain copy of the event, for a file a candidate imports.
 */
final class Ics {

	/**
	 * Build the VCALENDAR document (CRLF-delimited, folded at 75 octets).
	 *
	 * @param array<string, mixed> $event {
	 *     Event data.
	 *
	 *     @type string                    $uid         Stable unique id.
	 *     @type int                       $sequence    Revision counter (0+).
	 *     @type string                    $method      REQUEST, CANCEL or PUBLISH. A PUBLISH
	 *                                                  lists no attendees (RFC 5546 3.2.1).
	 *     @type string                    $summary     Event title, as stored.
	 *     @type string                    $description Long text, as stored.
	 *     @type string                    $location    Location or meeting link, as stored.
	 *     @type int                       $start       Start time (Unix, UTC).
	 *     @type int                       $duration    Duration in minutes.
	 *     @type int                       $dtstamp     Stamp time (Unix, UTC); defaults to start.
	 *     @type array{email:string,name:string} $organizer Organizer.
	 *     @type array<int, array{email:string,name:string}> $attendees Attendees. One with the
	 *                                                  organizer's address is left out, as
	 *                                                  they are the ORGANIZER, unless no
	 *                                                  one else would be left or the row
	 *                                                  is the candidate (`is_candidate`).
	 *     @type string                    $url         Optional event URL.
	 *     @type bool                      $uninvite    CANCEL only: the document removes the
	 *                                                  listed attendees, not the whole event,
	 *                                                  so it carries no STATUS (RFC 5546 3.2.5).
	 * }
	 *
	 * Summary, description, location and the organizer and attendee names
	 * arrive as stored for HTML pages (a job title from get_the_title() carries
	 * `&#8217;`, a sanitized field `&lt;`, a WordPress display name `&amp;`).
	 * A calendar shows them literally, so they are decoded here, once, and
	 * callers pass them undecoded.
	 *
	 * @return string
	 */
	public static function document( array $event ) {
		$method    = strtoupper( (string) ( $event['method'] ?? 'REQUEST' ) );
		$method    = in_array( $method, array( 'CANCEL', 'PUBLISH' ), true ) ? $method : 'REQUEST';
		$start     = (int) ( $event['start'] ?? 0 );
		$duration  = max( 1, (int) ( $event['duration'] ?? 30 ) );
		$dtstamp   = (int) ( $event['dtstamp'] ?? $start );
		$organizer = (array) ( $event['organizer'] ?? array() );
		$attendees = 'PUBLISH' === $method ? array() : self::without_organizer( (array) ( $event['attendees'] ?? array() ), (string) ( $organizer['email'] ?? '' ) );

		$lines   = array();
		$lines[] = 'BEGIN:VCALENDAR';
		$lines[] = 'VERSION:2.0';
		// The product, not the module: the identifier names who produced the
		// calendar document, which is the plugin.
		$lines[] = 'PRODID:-//Vakanssi//Vakanssi//EN';
		$lines[] = 'CALSCALE:GREGORIAN';
		$lines[] = 'METHOD:' . $method;
		$lines[] = 'BEGIN:VEVENT';
		$lines[] = self::prop( 'UID', (string) ( $event['uid'] ?? '' ) );
		$lines[] = self::prop( 'SEQUENCE', (string) (int) ( $event['sequence'] ?? 0 ) );
		$lines[] = self::prop( 'DTSTAMP', self::format_utc( $dtstamp ) );
		$lines[] = self::prop( 'DTSTART', self::format_utc( $start ) );
		$lines[] = self::prop( 'DTEND', self::format_utc( $start + $duration * 60 ) );
		$lines[] = self::prop( 'SUMMARY', self::escape_text( PlainText::from_html( $event['summary'] ?? '' ) ) );

		if ( '' !== (string) ( $event['description'] ?? '' ) ) {
			$lines[] = self::prop( 'DESCRIPTION', self::escape_text( PlainText::from_html( $event['description'] ) ) );
		}
		if ( '' !== (string) ( $event['location'] ?? '' ) ) {
			$lines[] = self::prop( 'LOCATION', self::escape_text( PlainText::from_html( $event['location'] ) ) );
		}
		if ( '' !== (string) ( $event['url'] ?? '' ) ) {
			$lines[] = self::prop( 'URL', (string) $event['url'] );
		}

		// RFC 5546 3.2.5: a CANCEL sets STATUS:CANCELLED to cancel the entire
		// event, and MUST NOT include it when uninviting specific attendees.
		$uninvite = 'CANCEL' === $method && ! empty( $event['uninvite'] );
		if ( ! $uninvite ) {
			$lines[] = self::prop( 'STATUS', 'CANCEL' === $method ? 'CANCELLED' : 'CONFIRMED' );
		}

		if ( ! empty( $organizer['email'] ) ) {
			$lines[] = self::prop(
				'ORGANIZER',
				'mailto:' . $organizer['email'],
				array( 'CN' => PlainText::from_html( $organizer['name'] ?? $organizer['email'] ) )
			);
		}

		foreach ( $attendees as $attendee ) {
			if ( empty( $attendee['email'] ) ) {
				continue;
			}
			$lines[] = self::prop(
				'ATTENDEE',
				'mailto:' . $attendee['email'],
				array(
					'CN'       => PlainText::from_html( $attendee['name'] ?? $attendee['email'] ),
					'ROLE'     => 'REQ-PARTICIPANT',
					'PARTSTAT' => 'NEEDS-ACTION',
					'RSVP'     => 'TRUE',
				)
			);
		}

		$lines[] = 'END:VEVENT';
		$lines[] = 'END:VCALENDAR';

		return implode( "\r\n", $lines ) . "\r\n";
	}

	/**
	 * The attendees minus anyone with the organizer's address.
	 *
	 * An organizer who is also on the interview was listed twice, as ORGANIZER
	 * and as an ATTENDEE whose answer is still NEEDS-ACTION, so their own
	 * calendar asked them to accept their own meeting. They are kept when they
	 * are the only attendee, because a REQUEST must name at least one
	 * (RFC 5546 3.2.2) and an uninvite CANCEL names the person it removes.
	 * The candidate's row (`is_candidate`) is never left out: their own
	 * document must name them, whatever address the organizer has.
	 *
	 * @param array<int, array<string, mixed>> $attendees       Attendee rows.
	 * @param string                           $organizer_email Organizer address.
	 * @return array<int, array<string, mixed>>
	 */
	private static function without_organizer( array $attendees, $organizer_email ) {
		$organizer_email = strtolower( trim( $organizer_email ) );
		if ( '' === $organizer_email ) {
			return $attendees;
		}

		$others = array();
		foreach ( $attendees as $attendee ) {
			if ( ! empty( $attendee['is_candidate'] ) || strtolower( trim( (string) ( $attendee['email'] ?? '' ) ) ) !== $organizer_email ) {
				$others[] = $attendee;
			}
		}

		return array() !== $others ? $others : $attendees;
	}

	/**
	 * Format a Unix timestamp as a UTC iCalendar date-time (e.g. 20260701T143000Z).
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	public static function format_utc( $timestamp ) {
		return gmdate( 'Ymd\THis\Z', (int) $timestamp );
	}

	/**
	 * Escape a TEXT value per RFC 5545 (backslash, semicolon, comma, newlines).
	 *
	 * @param string $value Raw text.
	 * @return string
	 */
	public static function escape_text( $value ) {
		$value = str_replace( '\\', '\\\\', (string) $value );
		$value = str_replace( array( ';', ',' ), array( '\\;', '\\,' ), $value );
		$value = str_replace( array( "\r\n", "\r", "\n" ), '\\n', $value );

		return $value;
	}

	/**
	 * Fold a content line to 75 octets, continuation lines prefixed with a space.
	 *
	 * Never splits a UTF-8 multi-byte sequence across the fold boundary.
	 *
	 * @param string $line Full content line.
	 * @return string
	 */
	public static function fold( $line ) {
		$line = (string) $line;
		$len  = strlen( $line );
		if ( $len <= 75 ) {
			return $line;
		}

		$out   = '';
		$pos   = 0;
		$chunk = 75;
		while ( $pos < $len ) {
			$take = (int) min( $chunk, $len - $pos );
			// Back off so we don't cut a UTF-8 continuation byte (10xxxxxx).
			while ( $take > 1 && $pos + $take < $len && ( ord( $line[ $pos + $take ] ) & 0xC0 ) === 0x80 ) {
				--$take;
			}
			$out  .= ( '' === $out ? '' : "\r\n " ) . substr( $line, $pos, $take );
			$pos  += $take;
			$chunk = 74; // Continuation lines carry a leading space.
		}

		return $out;
	}

	/**
	 * Assemble and fold a single property line (`NAME;PARAM=v:VALUE`).
	 *
	 * @param string                $name   Property name.
	 * @param string                $value  Property value (already escaped if TEXT).
	 * @param array<string, string> $params Parameter name => value pairs.
	 * @return string
	 */
	private static function prop( $name, $value, array $params = array() ) {
		$line = (string) $name;
		foreach ( $params as $key => $val ) {
			$line .= ';' . $key . '=' . self::param_value( (string) $val );
		}
		$line .= ':' . $value;

		return self::fold( $line );
	}

	/**
	 * Encode a parameter value (a CN), quoting when it contains reserved characters.
	 *
	 * RFC 5545 allows no double quote and no line break in a parameter value,
	 * so they used to be dropped, and `Dana "DJ" Levi` arrived as `Dana DJ Levi`.
	 * RFC 6868 section 3 encodes them instead: `^` as `^^`, a line break as
	 * `^n` and `"` as `^'`, with `^` first so the other two are not doubled.
	 *
	 * @param string $value Parameter value.
	 * @return string
	 */
	private static function param_value( $value ) {
		$value = str_replace( '^', '^^', (string) $value );
		$value = str_replace( array( "\r\n", "\r", "\n" ), '^n', $value );
		$value = str_replace( '"', "^'", $value );

		if ( preg_match( '/[;:,]/', $value ) ) {
			return '"' . $value . '"';
		}

		return $value;
	}
}
