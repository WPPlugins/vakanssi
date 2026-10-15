<?php
/**
 * Candidate initials monogram (avatar fallback).
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds a deterministic initials monogram for a candidate — the colored
 * "GH" chip shown on board cards and list rows so a recruiter can scan people
 * at a glance (and instantly recognise the same person appearing twice).
 *
 * Candidates never upload a photo, so this is a generated fallback: initials
 * from the name + a soft-tint colour pair chosen deterministically from the
 * candidate, so the same person always gets the same chip. Self-contained (no
 * Gravatar / external request — the applicant's email never leaves the site).
 * Every colour pair is a pale background + dark same-hue text, comfortably
 * above the WCAG 4.5:1 contrast floor. WP-free so it stays unit-testable.
 */
final class Monogram {

	/**
	 * Soft-tint palette: pale `bg` + dark same-hue `fg` (all pairs ≥ 4.5:1).
	 *
	 * @var array<int, array{bg: string, fg: string}>
	 */
	const PALETTE = array(
		array(
			'bg' => '#E8EEF9',
			'fg' => '#1D4E89',
		), // Blue.
		array(
			'bg' => '#DAF0EC',
			'fg' => '#0E6E62',
		), // Teal.
		array(
			'bg' => '#E4F1E2',
			'fg' => '#2C6A2E',
		), // Green.
		array(
			'bg' => '#F6ECD8',
			'fg' => '#855313',
		), // Amber.
		array(
			'bg' => '#FBE8DD',
			'fg' => '#97431F',
		), // Orange.
		array(
			'bg' => '#FAE4E7',
			'fg' => '#9A2B39',
		), // Rose.
		array(
			'bg' => '#EDE7F6',
			'fg' => '#573795',
		), // Purple.
		array(
			'bg' => '#DDEFF4',
			'fg' => '#135E77',
		), // Cyan.
	);

	/**
	 * Up to two uppercase initials for a name ("Grace Hopper" → "GH").
	 *
	 * @param string $name Full display name.
	 * @return string Initials, or "?" when the name is empty.
	 */
	public static function initials( $name ) {
		$name = trim( preg_replace( '/\s+/', ' ', (string) $name ) );
		if ( '' === $name ) {
			return '?';
		}

		$parts = explode( ' ', $name );
		if ( count( $parts ) >= 2 ) {
			$last = $parts[ count( $parts ) - 1 ];
			return self::upper( self::first_char( $parts[0] ) . self::first_char( $last ) );
		}

		return self::upper( self::mb_slice( $parts[0], 0, 2 ) );
	}

	/**
	 * The colour pair for a candidate, keyed on a stable seed (candidate id) so
	 * the same person always maps to the same colour; falls back to hashing the
	 * name when there is no id (e.g. email-less applicants).
	 *
	 * @param int    $seed Stable seed (candidate id).
	 * @param string $name Name (used only when $seed <= 0).
	 * @return array{bg: string, fg: string}
	 */
	public static function color( $seed, $name = '' ) {
		$count = count( self::PALETTE );
		$seed  = (int) $seed;
		$index = $seed > 0 ? $seed : (int) crc32( (string) $name );

		return self::PALETTE[ abs( $index ) % $count ];
	}

	/**
	 * The full monogram descriptor for a candidate.
	 *
	 * @param int    $seed Stable seed (candidate id).
	 * @param string $name Full display name.
	 * @return array{initials: string, bg: string, fg: string}
	 */
	public static function for_candidate( $seed, $name ) {
		$color = self::color( $seed, $name );

		return array(
			'initials' => self::initials( $name ),
			'bg'       => $color['bg'],
			'fg'       => $color['fg'],
		);
	}

	/**
	 * First character of a word (multibyte-safe).
	 *
	 * @param string $word Word.
	 * @return string
	 */
	private static function first_char( $word ) {
		return self::mb_slice( $word, 0, 1 );
	}

	/**
	 * Multibyte substring with a graceful fallback when mbstring is absent.
	 *
	 * @param string $value Value.
	 * @param int    $start Start offset.
	 * @param int    $length Length.
	 * @return string
	 */
	private static function mb_slice( $value, $start, $length ) {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, $start, $length, 'UTF-8' );
		}

		return substr( $value, $start, $length );
	}

	/**
	 * Uppercase (multibyte-safe).
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function upper( $value ) {
		if ( function_exists( 'mb_strtoupper' ) ) {
			return mb_strtoupper( $value, 'UTF-8' );
		}

		return strtoupper( $value );
	}
}
