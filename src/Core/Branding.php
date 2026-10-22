<?php
/**
 * Candidate-facing brand accent: one admin-set color, one derived palette.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A single brand accent (Settings -> General -> Company, "Brand color") drives every
 * candidate-facing surface: the careers list, the single job page, the
 * application form, and the candidate emails. Previously each surface hardcoded its own steel
 * blue, so the pages, the emails, and the site's own theme never matched.
 *
 * From the one hex the admin picks, {@see palette()} derives the full set of
 * accent roles the `--vakanssi-*` token contract already expects (fill,
 * hover-fill, text-on-fill, light tint, tint border, focus ring). The
 * derivation is pure and self-contained so the same values render on a page
 * (CSS custom properties) and, later, could feed the email shell.
 *
 * The one rule it will not break is legibility: an accent is darkened just
 * enough to clear 4.5:1 on white before it is ever used behind white text or
 * as link text, so a pale color an admin picks stays readable rather than
 * turning a button into invisible text. That is the same reason the brand's
 * own teal is used at teal-700 for fills — see docs/design-tokens.md.
 */
final class Branding {

	/**
	 * The option holding the accent, under `accent_color`. It lives in the email
	 * settings option for history; Settings -> General edits it (see
	 * Admin::save_brand_color()) and the Emails tab only carries it through.
	 */
	const OPTION = 'vakanssi_email_settings';

	/**
	 * Default accent: Body Teal at the white-text-safe step (teal-700). Matches
	 * the email shell default so pages and mail agree out of the box.
	 */
	const DEFAULT_ACCENT = '#0f766e';

	/**
	 * Minimum contrast the accent must clear on white before it carries text.
	 */
	const MIN_ON_WHITE = 4.5;

	/**
	 * The admin-chosen accent, validated, or the brand default.
	 *
	 * @return string Six-digit lowercase hex.
	 */
	public static function accent() {
		$settings = (array) get_option( self::OPTION, array() );
		$raw      = isset( $settings['accent_color'] ) ? (string) $settings['accent_color'] : '';

		return self::normalize_hex( $raw ) ?? self::DEFAULT_ACCENT;
	}

	/**
	 * Derive the full accent role set from one hex.
	 *
	 * @param string $raw Any hex; invalid input falls back to the brand default.
	 * @return array{accent:string, accent_strong:string, accent_contrast:string, accent_tint:string, accent_tint_border:string, focus_ring:string}
	 */
	public static function palette( $raw ) {
		$base = self::normalize_hex( (string) $raw ) ?? self::DEFAULT_ACCENT;

		// Guarantee the fill/text color clears 4.5:1 on white. A dark pick (teal,
		// navy) is returned unchanged; a pale pick is darkened along its own hue
		// until it is legible, never past black.
		$accent = self::darken_to_contrast( $base, self::MIN_ON_WHITE );

		return array(
			// Fill + border + link. Legible on white by construction, so white
			// text on it (accent_contrast) is legible too (contrast is symmetric).
			'accent'             => $accent,
			// Hover / active fill: the same color a step darker.
			'accent_strong'      => self::mix( $accent, '#000000', 0.82 ),
			// Text on an accent fill. White is always safe here because `accent`
			// itself clears 4.5:1 on white.
			'accent_contrast'    => '#ffffff',
			// Light wash behind selected rows / hovered cards.
			'accent_tint'        => self::mix( $accent, '#ffffff', 0.10 ),
			'accent_tint_border' => self::mix( $accent, '#ffffff', 0.28 ),
			// Focus ring: the accent at low alpha.
			'focus_ring'         => self::rgba( $accent, 0.28 ),
		);
	}

	/**
	 * The accent palette as `--vakanssi-*` custom-property declarations.
	 *
	 * @param string|null $raw Explicit hex, or null to read the setting.
	 * @return string e.g. `--vakanssi-accent:#0f766e;...`
	 */
	public static function css_declarations( $raw = null ) {
		$p = self::palette( null === $raw ? self::accent() : $raw );

		return '--vakanssi-accent:' . $p['accent'] . ';'
			. '--vakanssi-accent-strong:' . $p['accent_strong'] . ';'
			. '--vakanssi-accent-contrast:' . $p['accent_contrast'] . ';'
			. '--vakanssi-accent-tint:' . $p['accent_tint'] . ';'
			. '--vakanssi-accent-tint-border:' . $p['accent_tint_border'] . ';'
			. '--vakanssi-focus-ring:' . $p['focus_ring'] . ';';
	}

	/**
	 * A `:root{}` block overriding the accent tokens, for wp_add_inline_style.
	 *
	 * @param string|null $raw Explicit hex, or null to read the setting.
	 * @return string
	 */
	public static function inline_style( $raw = null ) {
		return ':root{' . self::css_declarations( $raw ) . '}';
	}

	// -- Pure color math ------------------------------------------------------

	/**
	 * Validate + lowercase a hex color. Accepts #rgb and #rrggbb.
	 *
	 * @param string $hex Candidate.
	 * @return string|null Six-digit lowercase hex, or null when invalid.
	 */
	public static function normalize_hex( $hex ) {
		$hex = strtolower( trim( (string) $hex ) );

		if ( preg_match( '/^#([0-9a-f]{3})$/', $hex, $m ) ) {
			$hex = '#' . $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2];
		}

		return preg_match( '/^#[0-9a-f]{6}$/', $hex ) ? $hex : null;
	}

	/**
	 * Hex to [r, g, b] (0-255).
	 *
	 * @param string $hex Six-digit hex.
	 * @return array{0:int,1:int,2:int}
	 */
	public static function hex_to_rgb( $hex ) {
		$hex = self::normalize_hex( $hex ) ?? '#000000';

		return array(
			(int) hexdec( substr( $hex, 1, 2 ) ),
			(int) hexdec( substr( $hex, 3, 2 ) ),
			(int) hexdec( substr( $hex, 5, 2 ) ),
		);
	}

	/**
	 * WCAG relative luminance of a hex color (0-1).
	 *
	 * @param string $hex Hex.
	 * @return float
	 */
	public static function luminance( $hex ) {
		$lin = array();
		foreach ( self::hex_to_rgb( $hex ) as $c ) {
			$s     = $c / 255;
			$lin[] = $s <= 0.03928 ? $s / 12.92 : pow( ( $s + 0.055 ) / 1.055, 2.4 );
		}

		return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
	}

	/**
	 * WCAG contrast ratio between two hex colors (1-21).
	 *
	 * @param string $a Hex.
	 * @param string $b Hex.
	 * @return float
	 */
	public static function contrast( $a, $b ) {
		$la = self::luminance( $a );
		$lb = self::luminance( $b );
		$hi = max( $la, $lb );
		$lo = min( $la, $lb );

		return ( $hi + 0.05 ) / ( $lo + 0.05 );
	}

	/**
	 * Mix a hex toward a target hex. Weight is the fraction of $hex kept.
	 *
	 * @param string $hex    Base hex.
	 * @param string $target Target hex.
	 * @param float  $weight 0..1 fraction of $hex retained (rest is $target).
	 * @return string Six-digit hex.
	 */
	public static function mix( $hex, $target, $weight ) {
		$weight = max( 0.0, min( 1.0, (float) $weight ) );
		$a      = self::hex_to_rgb( $hex );
		$b      = self::hex_to_rgb( $target );

		$out = '#';
		for ( $i = 0; $i < 3; $i++ ) {
			$v    = (int) round( $a[ $i ] * $weight + $b[ $i ] * ( 1 - $weight ) );
			$out .= str_pad( dechex( max( 0, min( 255, $v ) ) ), 2, '0', STR_PAD_LEFT );
		}

		return $out;
	}

	/**
	 * Darken a hex along its hue (mixing toward black) until it clears $min
	 * contrast on white. Returns the input unchanged when it already passes.
	 *
	 * @param string $hex Hex.
	 * @param float  $min Minimum contrast on white.
	 * @return string Six-digit hex.
	 */
	public static function darken_to_contrast( $hex, $min ) {
		$hex = self::normalize_hex( $hex ) ?? '#000000';

		// Step from the original (weight 1.0) toward black; the first shade that
		// clears $min wins, so a passing color returns immediately.
		for ( $w = 100; $w >= 0; $w -= 2 ) {
			$shade = self::mix( $hex, '#000000', $w / 100 );
			if ( self::contrast( $shade, '#ffffff' ) >= $min ) {
				return $shade;
			}
		}

		return '#000000';
	}

	/**
	 * A hex as an `rgba(r,g,b,a)` string.
	 *
	 * @param string $hex   Hex.
	 * @param float  $alpha 0..1.
	 * @return string
	 */
	public static function rgba( $hex, $alpha ) {
		list( $r, $g, $b ) = self::hex_to_rgb( $hex );
		$alpha             = max( 0.0, min( 1.0, (float) $alpha ) );

		return 'rgba(' . $r . ',' . $g . ',' . $b . ',' . rtrim( rtrim( number_format( $alpha, 2, '.', '' ), '0' ), '.' ) . ')';
	}
}
