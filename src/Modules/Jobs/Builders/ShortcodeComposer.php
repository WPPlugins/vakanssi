<?php
/**
 * Pure settings → [vakanssi_jobs] shortcode composer shared by the builder widgets.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs\Builders;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns a page-builder settings array (Elementor widget settings, Divi module
 * props) into a `[vakanssi_jobs …]` shortcode string.
 *
 * Deliberately pure — no WordPress and no builder APIs — so the mapping that
 * both the Elementor widget and the Divi module rely on is unit-testable on a
 * site with neither builder installed. Guarantees:
 *
 * - Only whitelisted attributes are emitted; a builder's internal settings
 *   keys (Elementor's `_margin` etc.) can never leak into the shortcode.
 * - Attributes equal to the shortcode's own defaults are omitted, so the
 *   composed string stays minimal and future default changes flow through.
 * - Values are sanitized so no setting can break out of its attribute or the
 *   shortcode itself: `[`, `]` and `"` are removed (WordPress parses
 *   double-quoted attribute values, and `]` terminates the tag). Contextual
 *   output escaping stays where it belongs — in the shortcode renderer.
 * - Builder boolean vocabularies are normalized: Elementor switchers
 *   ('yes'/''), Divi yes/no buttons ('on'/'off'), and plain booleans all
 *   become the 'true'/'false' strings the shortcode expects.
 */
final class ShortcodeComposer {

	/**
	 * The shortcode tag being composed.
	 */
	const TAG = 'vakanssi_jobs';

	/**
	 * The shortcode's default limit (mirrors Shortcodes::render_jobs()).
	 */
	const DEFAULT_LIMIT = 20;

	/**
	 * Free-text attributes; empty after sanitizing means "use the default".
	 *
	 * @var string[]
	 */
	private static $text_atts = array( 'department', 'location', 'empty_message' );

	/**
	 * Boolean attributes and their shortcode defaults.
	 *
	 * @var array<string, bool>
	 */
	private static $bool_atts = array(
		'paginate'       => true,
		'filters'        => true,
		'show_location'  => true,
		'show_type'      => true,
		'show_workplace' => true,
	);

	/**
	 * Command-bar controls, in render order — mirrors Shortcodes::BAR_CONTROLS.
	 *
	 * Duplicated rather than referenced on purpose: this class is pure by
	 * design (see the class docblock) and unit-tested with no WordPress loaded,
	 * so it must not pull in a class that guards on ABSPATH. Same reasoning as
	 * DEFAULT_LIMIT above.
	 *
	 * @var string[]
	 */
	private static $bar_controls = array( 'search', 'department', 'remote', 'sort' );

	/**
	 * Compose the `[vakanssi_jobs]` shortcode string for a builder settings array.
	 *
	 * @param array<string, mixed> $settings Raw builder settings/props.
	 * @return string Well-formed shortcode, e.g. `[vakanssi_jobs layout="grid" limit="10"]`.
	 */
	public static function shortcode_from_settings( array $settings ) {
		$atts = array();

		// Layout: strict whitelist; anything unrecognized falls back to the default.
		if ( isset( $settings['layout'] ) ) {
			$layout = strtolower( trim( (string) $settings['layout'] ) );
			if ( 'grid' === $layout ) {
				$atts['layout'] = 'grid';
			}
		}

		// Limit: positive integers only; the default is omitted.
		if ( isset( $settings['limit'] ) && is_numeric( $settings['limit'] ) ) {
			$limit = (int) $settings['limit'];
			if ( $limit > 0 && self::DEFAULT_LIMIT !== $limit ) {
				$atts['limit'] = (string) $limit;
			}
		}

		foreach ( self::$text_atts as $key ) {
			if ( ! isset( $settings[ $key ] ) ) {
				continue;
			}
			$value = self::sanitize_value( (string) $settings[ $key ] );
			if ( '' !== $value ) {
				$atts[ $key ] = $value;
			}
		}

		foreach ( self::$bool_atts as $key => $default ) {
			if ( ! array_key_exists( $key, $settings ) ) {
				continue;
			}
			$on = self::truthy( $settings[ $key ] );
			if ( $on !== $default ) {
				$atts[ $key ] = $on ? 'true' : 'false';
			}
		}

		// `filters` doubles as the control list. A named subset replaces the
		// plain true/false; naming all of them is the default and stays omitted,
		// so the composed shortcode keeps tracking the shortcode's own default.
		// Clearing the picker means none — the same as unchecking every box in
		// the Gutenberg block — so it collapses to filters="false" rather than
		// silently reverting to all. A builder that never set the key at all is
		// skipped entirely by the isset() guard and keeps the default.
		if ( ! isset( $atts['filters'] ) && isset( $settings['filter_controls'] ) ) {
			// Builders disagree on how a multi-select carries its value:
			// Elementor hands back an array, Divi's multi-selects are
			// comma-separated strings. Normalising both here keeps "cleared"
			// meaning none in every builder, which is the invariant that lets
			// the Gutenberg block and the widgets behave identically.
			$picked = $settings['filter_controls'];
			if ( is_scalar( $picked ) ) {
				$picked = '' === trim( (string) $picked ) ? array() : explode( ',', (string) $picked );
			}

			$controls = is_array( $picked )
				? array_values(
					array_intersect(
						self::$bar_controls,
						array_map(
							static function ( $name ) {
								return is_scalar( $name ) ? trim( (string) $name ) : '';
							},
							$picked
						)
					)
				)
				: array();

			if ( ! $controls ) {
				$atts['filters'] = 'false';
			} elseif ( count( $controls ) !== count( self::$bar_controls ) ) {
				$atts['filters'] = implode( ',', $controls );
			}
		}

		$shortcode = '[' . self::TAG;
		foreach ( $atts as $key => $value ) {
			$shortcode .= ' ' . $key . '="' . $value . '"';
		}

		return $shortcode . ']';
	}

	/**
	 * Normalize the builders' boolean vocabularies to a real boolean.
	 *
	 * Truthy: true, 1, '1', 'yes' (Elementor switcher), 'on' (Divi yes/no
	 * button), 'true'. Everything else — including Elementor's unchecked ''
	 * and Divi's 'off' — is false.
	 *
	 * @param mixed $value Raw setting value.
	 * @return bool
	 */
	public static function truthy( $value ) {
		if ( true === $value || 1 === $value ) {
			return true;
		}
		if ( ! is_string( $value ) ) {
			return false;
		}

		return in_array( strtolower( trim( $value ) ), array( '1', 'yes', 'on', 'true' ), true );
	}

	/**
	 * Make a value safe to embed in a double-quoted shortcode attribute.
	 *
	 * Strips the three characters that could terminate the attribute or the
	 * shortcode tag (`"`, `[`, `]`), replaces control characters, and
	 * collapses whitespace.
	 *
	 * @param string $value Raw setting value.
	 * @return string
	 */
	public static function sanitize_value( $value ) {
		$value = str_replace( array( '[', ']', '"' ), '', $value );
		$value = (string) preg_replace( '/[\x00-\x1f\x7f]/', ' ', $value );
		$value = (string) preg_replace( '/\s+/', ' ', $value );

		return trim( $value );
	}
}
