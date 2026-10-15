<?php
/**
 * Stored text as the plain text a non-HTML output needs.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decodes HTML entities in text that was stored for HTML pages.
 *
 * Job titles are stored as get_the_title() returns them, so an apostrophe is
 * `&#8217;` and an ampersand `&#038;`. Interview titles and locations go through
 * sanitize_text_field(), and notes through sanitize_textarea_field(); both turn
 * a lone `<` into `&lt;`. An HTML page shows those as the characters they
 * stand for. A calendar event, a CSV cell, JSON-LD, any other JSON payload and
 * the text the admin screens render from JSON show them literally.
 *
 * WP-free, so the unit suite can call it.
 */
final class PlainText {

	/**
	 * Decode once, where a value leaves for a non-HTML output.
	 *
	 * Call it exactly once per value: a second decode turns text that reads
	 * `&amp;` into `&`. An HTML output handed a decoded value must still escape
	 * it with esc_html(); because esc_html() does not double-encode, a title
	 * whose visible text is itself an entity (`&amp;`) then shows as `&`.
	 *
	 * @param mixed $value Stored text.
	 * @return string
	 */
	public static function from_html( $value ) {
		return html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
