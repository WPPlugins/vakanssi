<?php
/**
 * wp_kses() allowlists for the plugin's inline SVG icons and for markup that mixes
 * those icons with short escaped text.
 *
 * Lives in Support, not Admin, because both the admin chrome and the candidate facing
 * careers listing output icons, and Modules must not depend on Admin.
 *
 * NOTE ON viewbox: wp_kses() lowercases attribute names, so the key must be `viewbox`,
 * not `viewBox`. That is correct and harmless for inline SVG: the HTML5 parser's
 * "adjust SVG attributes" step maps `viewbox` back to `viewBox` when it builds the
 * element, so the icon scales exactly as before. Measured in Chrome: a kses'd 24x24
 * icon in a 32px box still renders its r="8" circle at 21.33px. This does NOT hold in
 * XML or XHTML parsing, so do not reuse these icons in a feed or an XML document.
 *
 * @package Vakanssi\Support
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Static wp_kses() allowlists.
 */
class Svg {

	/**
	 * Presentation attributes any element in the icon set may carry.
	 *
	 * @return array<string, bool>
	 */
	private static function shared() {
		return array(
			'class'           => true,
			'fill'            => true,
			'fill-rule'       => true,
			'clip-rule'       => true,
			'stroke'          => true,
			'stroke-width'    => true,
			'stroke-linecap'  => true,
			'stroke-linejoin' => true,
			'opacity'         => true,
			'transform'       => true,
		);
	}

	/**
	 * Allowlist for a standalone inline SVG icon.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function icons() {
		static $allowed = null;
		if ( null !== $allowed ) {
			return $allowed;
		}

		$shared = self::shared();

		$allowed = array(
			'svg'      => $shared + array(
				'xmlns'               => true,
				'viewbox'             => true,
				'width'               => true,
				'height'              => true,
				'role'                => true,
				'aria-hidden'         => true,
				'aria-label'          => true,
				'aria-labelledby'     => true,
				'focusable'           => true,
				'preserveaspectratio' => true,
			),
			'g'        => $shared,
			'title'    => array( 'id' => true ),
			'desc'     => array( 'id' => true ),
			'path'     => $shared + array( 'd' => true ),
			'circle'   => $shared + array(
				'cx' => true,
				'cy' => true,
				'r'  => true,
			),
			'ellipse'  => $shared + array(
				'cx' => true,
				'cy' => true,
				'rx' => true,
				'ry' => true,
			),
			'rect'     => $shared + array(
				'x'      => true,
				'y'      => true,
				'width'  => true,
				'height' => true,
				'rx'     => true,
				'ry'     => true,
			),
			'line'     => $shared + array(
				'x1' => true,
				'y1' => true,
				'x2' => true,
				'y2' => true,
			),
			'polyline' => $shared + array( 'points' => true ),
			'polygon'  => $shared + array( 'points' => true ),
			// Only RecruiterDashboard's weekly-applications chart emits <text>
			// (its axis ticks and week labels); no icon does. x/y position it,
			// text-anchor sets the label's alignment relative to that point.
			'text'     => $shared + array(
				'x'           => true,
				'y'           => true,
				'text-anchor' => true,
			),
		);

		return $allowed;
	}

	/**
	 * Post-content markup plus icons plus <bdi>.
	 *
	 * Plain wp_kses_post() drops <svg> entirely and drops <bdi>, which the paginated
	 * listing's range readout relies on for bidirectional isolation under he_IL.
	 *
	 * Not memoised: wp_kses_allowed_html( 'post' ) is filterable per context.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function rich() {
		return array_merge(
			wp_kses_allowed_html( 'post' ),
			self::icons(),
			array(
				'bdi' => array(
					'class' => true,
					'dir'   => true,
				),
			)
		);
	}

	/**
	 * Elements removed together with everything inside them before wp_kses()
	 * runs. wp_kses() removes a disallowed element's TAGS but keeps its
	 * contents, so a callback printing `<script>f()</script>` or
	 * `<style>.x{}</style>` would otherwise leave `f()` or `.x{}` on the page
	 * as visible text. <embed> is a void element, so wp_kses() removing its tag
	 * is enough.
	 */
	const STRIPPED_WITH_CONTENTS = array( 'script', 'style', 'noscript', 'template', 'iframe', 'object', 'noembed', 'noframes', 'xmp' );

	/**
	 * Elements whose contents are text up to their own closing tag (outside
	 * SVG and MathML), so a `<script>` written inside them is not a tag.
	 */
	const RCDATA_ELEMENTS = array( 'textarea', 'title' );

	/**
	 * Prepare markup for wp_kses(): remove the elements in
	 * STRIPPED_WITH_CONTENTS together with their contents, and rewrite what
	 * wp_kses() would otherwise read differently from a browser.
	 *
	 * Every place plugin markup that carries filter or action output leaves
	 * the plugin (shortcodes, the_content, block and builder render
	 * callbacks, templates, the consent label) escapes it as
	 * `wp_kses( Svg::strip_unsafe_elements( $html ), Svg::<allowlist>() )`.
	 * wp_kses() stays visible at each of those sites.
	 *
	 * WHY IT ALSO REWRITES. This reads markup the way a browser does, but
	 * wp_kses() does not: it ends a tag at the first `>` even inside a quoted
	 * attribute value, and ends a comment at the first `>` once the comment
	 * spans a line. Handing it browser-shaped markup unchanged let a script
	 * body through as text (`<a title="<script>x()</script>">` printed `x()`).
	 * So everything wp_kses() could misread is either dropped, when a browser
	 * never shows it, or rewritten into the equivalent HTML both read alike:
	 *
	 * - comments (`<!-- … -->`, `<!-->`, `<!--->`, `--!>`) and other markup
	 *   declarations (`<!…>`, `<?…>`, `</ …>`) are dropped;
	 * - `<` and `>` inside attribute values, inside <textarea>/<title> text
	 *   and inside an SVG/MathML CDATA section become `&lt;` and `&gt;`, as
	 *   does a `<` that does not start a tag;
	 * - an element in STRIPPED_WITH_CONTENTS is dropped through its closing
	 *   tag (`</name` then whitespace, `/` or `>`, through the next `>`). A
	 *   <script> inside SVG or MathML whose content opens a CDATA section is
	 *   searched for its closing tag only after the section ends.
	 *
	 * An element, comment or CDATA section with no end loses only its opening
	 * (`<script>`, `<!--`, `<![CDATA[`), because dropping the plugin's own
	 * markup after an extension's broken one is worse than showing the
	 * extension's junk. A tag that never ends (no `>`, or an unclosed quote)
	 * is dropped up to where it gives out, and the scan resumes there.
	 *
	 * This runs on every fragment that contains a `<`: there is no shortcut
	 * on whether a removed element appears, because a comment or a `>`
	 * inside an attribute value is misread by wp_kses() on its own.
	 *
	 * KNOWN LIMITS. Nothing a browser would run is ever printed as code, but
	 * some complex or malformed shapes can show text that a browser would have
	 * hidden or treated as markup: markup inside SVG or MathML elements (this
	 * tracks only roughly where SVG/MathML starts and ends, so integration
	 * points such as <foreignObject>, <desc> or an SVG <title>, breakout tags,
	 * an unquoted value ending in `/` or a stray `</math>` inside <svg> can
	 * leave hidden text visible), a <template> inside a <template>, a `</template>`
	 * inside a template's textarea or attribute, the legacy
	 * `<script><!-- document.write('<script…></script>') //--></script>`
	 * idiom, and a CDATA section that is not the first thing in a foreign
	 * <script>.
	 *
	 * One forward pass with a cursor and no regular expression; every search
	 * is cached for the scan, so the cost is linear in the input.
	 *
	 * @param string $html Markup.
	 * @return string
	 */
	public static function strip_unsafe_elements( $html ) {
		$html  = (string) $html;
		$lower = strtolower( $html ); // Byte for byte, so offsets match $html.

		// No fast path on the presence of a removed element: a comment or a
		// `>` inside an attribute value is misread by wp_kses() on its own,
		// so every fragment with a tag in it gets the full scan.
		if ( false === strpos( $html, '<' ) ) {
			return $html;
		}

		$len     = strlen( $html );
		$out     = '';
		$pos     = 0;
		$foreign = 0; // Depth inside <svg>/<math>.
		$memo    = array();

		while ( $pos < $len ) {
			$lt = strpos( $html, '<', $pos );
			if ( false === $lt ) {
				$out .= substr( $html, $pos );
				break;
			}
			$out .= substr( $html, $pos, $lt - $pos );
			$pos  = $lt + 1;
			$next = $pos < $len ? $html[ $pos ] : '';

			// Comments and other markup declarations: never shown, dropped.
			if ( '!' === $next || '?' === $next ) {
				if ( $foreign > 0 && '<![CDATA[' === substr( $html, $lt, 9 ) ) {
					// Foreign CDATA is text. Unclosed, only the marker goes:
					// the rest may be the plugin's own markup.
					$end = self::find( $html, ']]>', $lt + 9, $memo );
					if ( false === $end ) {
						$pos = $lt + 9;
						continue;
					}
					$out .= self::text( substr( $html, $lt + 9, $end - $lt - 9 ) );
					$pos  = $end + 3;
					continue;
				}
				// Unclosed, only the opening `<!--`, `<!` or `<?` goes, for
				// the same reason.
				$end = '<!--' === substr( $html, $lt, 4 )
					? self::comment_end( $html, $lt, $memo )
					: self::through_gt( $html, $lt + 2, $memo );
				if ( null === $end ) {
					$end = $lt + ( '<!--' === substr( $html, $lt, 4 ) ? 4 : 2 );
				}
				$pos = $end;
				continue;
			}

			$is_end = '/' === $next;
			$start  = $lt + ( $is_end ? 2 : 1 );
			if ( $start >= $len || ! ctype_alpha( $html[ $start ] ) ) {
				if ( $is_end && $start < $len ) {
					// `</>` is ignored and `</ x>` is a bogus comment; with no
					// `>` ahead, only the `</` goes.
					$end = '>' === $html[ $start ] ? $start + 1 : self::through_gt( $html, $start, $memo );
					$pos = null === $end ? $start : $end;
					continue;
				}
				$out .= '&lt;'; // Not a tag.
				continue;
			}

			$name_len = strcspn( $html, " \t\n\r\f/>", $start );
			$name     = substr( $lower, $start, $name_len );
			$tag      = self::read_tag( $html, $start + $name_len, $len, $memo );
			if ( isset( $tag['fail'] ) ) {
				// A tag that never ends: no `>` ahead, or a quote that never
				// closes. A browser shows none of it, so it is dropped up to
				// where it gives out (the unclosed quote, or the end), and
				// scanning resumes there so markup after it is kept.
				$pos = $tag['fail'] < $len ? $tag['fail'] + 1 : $len;
				continue;
			}
			$tag_end = $tag['end'];
			$markup  = '<' . ( $is_end ? '/' : '' ) . substr( $html, $start, $name_len ) . $tag['text'];

			if ( $is_end ) {
				if ( $foreign > 0 && ( 'svg' === $name || 'math' === $name ) ) {
					--$foreign;
				}
				$out .= $markup;
				$pos  = $tag_end;
				continue;
			}

			$self_closing = '/' === $html[ $tag_end - 2 ];
			if ( ( 'svg' === $name || 'math' === $name ) && ! $self_closing ) {
				++$foreign;
			}

			if ( in_array( $name, self::STRIPPED_WITH_CONTENTS, true ) ) {
				if ( $foreign > 0 && $self_closing ) {
					$pos = $tag_end; // `<script/>` in SVG is an empty element.
					continue;
				}
				$from = $tag_end;
				if ( 'script' === $name && $foreign > 0 ) {
					$lead = $from + strspn( $html, " \t\n\r\f", $from );
					if ( '<![CDATA[' === substr( $html, $lead, 9 ) ) {
						$cdata_end = self::find( $html, ']]>', $lead + 9, $memo );
						if ( false !== $cdata_end ) {
							$from = $cdata_end + 3;
						}
					}
				}
				$close = self::closer( $html, $lower, $name, $from, $len, $memo );
				// No closing tag: drop only the opening tag.
				$pos = null === $close ? $tag_end : $close['end'];
				continue;
			}

			$out .= $markup;
			$pos  = $tag_end;

			if ( 0 === $foreign && in_array( $name, self::RCDATA_ELEMENTS, true ) ) {
				$close = self::closer( $html, $lower, $name, $tag_end, $len, $memo );
				if ( null !== $close ) {
					$out .= self::text( substr( $html, $tag_end, $close['at'] - $tag_end ) ) . $close['markup'];
					$pos  = $close['end'];
				}
			}
		}

		return $out;
	}

	/**
	 * `<` and `>` as character references: the same text to a browser, and
	 * no tag to wp_kses().
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function text( $text ) {
		return str_replace( array( '<', '>' ), array( '&lt;', '&gt;' ), $text );
	}

	/**
	 * Where a comment opened at $lt ends, as a browser reads it: `<!-->` and
	 * `<!--->` are whole comments, and `-->` or `--!>` closes one.
	 *
	 * @param string              $html Markup.
	 * @param int                 $lt   Offset of `<!--`.
	 * @param array<string,mixed> $memo Search cache shared by one scan.
	 * @return int|null Offset just past the comment, or null when unclosed.
	 */
	private static function comment_end( $html, $lt, array &$memo ) {
		if ( '>' === substr( $html, $lt + 4, 1 ) ) {
			return $lt + 5;
		}
		if ( '->' === substr( $html, $lt + 4, 2 ) ) {
			return $lt + 6;
		}
		$a = self::find( $html, '-->', $lt + 4, $memo );
		$b = self::find( $html, '--!>', $lt + 4, $memo );
		if ( false === $a && false === $b ) {
			return null;
		}
		if ( false === $a || ( false !== $b && $b < $a ) ) {
			return $b + 4;
		}
		return $a + 3;
	}

	/**
	 * Offset just past the next `>` at or after $from, or null when none.
	 *
	 * @param string              $html Markup.
	 * @param int                 $from Offset.
	 * @param array<string,mixed> $memo Search cache shared by one scan.
	 * @return int|null
	 */
	private static function through_gt( $html, $from, array &$memo ) {
		$gt = self::find( $html, '>', $from, $memo );
		return false === $gt ? null : $gt + 1;
	}

	/**
	 * Read a tag's attributes from just past its name to just past its `>`,
	 * as a browser does (a `>` inside a quoted value does not end it).
	 *
	 * Returns `array( 'end' => offset, 'text' => attributes and `>`, with any
	 * `<` or `>` inside a value rewritten as a character reference )`, or
	 * `array( 'fail' => offset )` for a tag that never ends: no `>` ahead, or
	 * a quote that never closes (the offset is how far it reaches).
	 *
	 * @param string              $html Markup.
	 * @param int                 $p    Offset just past the tag name.
	 * @param int                 $len  strlen( $html ).
	 * @param array<string,mixed> $memo Search cache shared by one scan.
	 * @return array<string,mixed>
	 */
	private static function read_tag( $html, $p, $len, array &$memo ) {
		// Common case: no quote and no stray `<` before the next `>`.
		$span = strcspn( $html, '>"\'<', $p );
		if ( $p + $span < $len && '>' === $html[ $p + $span ] ) {
			return array(
				'end'  => $p + $span + 1,
				'text' => substr( $html, $p, $span + 1 ),
			);
		}

		if ( ! isset( $memo['last_gt'] ) ) {
			$last            = strrpos( $html, '>' );
			$memo['last_gt'] = false === $last ? -1 : $last;
		}
		if ( $p > $memo['last_gt'] ) {
			return array( 'fail' => $len );
		}

		$text = '';
		while ( $p < $len ) {
			$ws    = strspn( $html, " \t\n\r\f/", $p );
			$text .= substr( $html, $p, $ws );
			$p    += $ws;
			if ( $p >= $len ) {
				break;
			}
			if ( '>' === $html[ $p ] ) {
				return array(
					'end'  => $p + 1,
					'text' => $text . '>',
				);
			}
			// Attribute name (at least one byte, so the cursor always moves).
			$n     = max( 1, strcspn( $html, " \t\n\r\f/>=", $p ) );
			$text .= self::text( substr( $html, $p, $n ) );
			$p    += $n;
			$ws    = strspn( $html, " \t\n\r\f", $p );
			$text .= substr( $html, $p, $ws );
			$p    += $ws;
			if ( $p < $len && '=' === $html[ $p ] ) {
				$text .= '=';
				++$p;
				$ws    = strspn( $html, " \t\n\r\f", $p );
				$text .= substr( $html, $p, $ws );
				$p    += $ws;
				if ( $p >= $len ) {
					break;
				}
				$quote = $html[ $p ];
				if ( '"' === $quote || "'" === $quote ) {
					$closing = self::find( $html, $quote, $p + 1, $memo );
					if ( false === $closing ) {
						return array( 'fail' => $p );
					}
					$text .= $quote . self::text( substr( $html, $p + 1, $closing - $p - 1 ) ) . $quote;
					$p     = $closing + 1;
				} else {
					$v     = strcspn( $html, " \t\n\r\f>", $p );
					$text .= self::text( substr( $html, $p, $v ) );
					$p    += $v;
				}
			}
		}
		return array( 'fail' => $len );
	}

	/**
	 * The closing tag of $name at or after $from: `array( 'at' => offset of
	 * `</`, 'end' => offset just past it, 'markup' => the tag as rewritten
	 * by read_tag() )`, or null when there is none.
	 *
	 * Cached per element name as (searched from, answer): any later search
	 * starting between those two offsets has the same answer, which keeps
	 * input full of near-miss closers (`</scriptx>`) linear.
	 *
	 * @param string              $html  Markup.
	 * @param string              $lower strtolower( $html ).
	 * @param string              $name  Lower-case element name.
	 * @param int                 $from  Offset to search from.
	 * @param int                 $len   strlen( $html ).
	 * @param array<string,mixed> $memo  Search cache shared by one scan.
	 * @return array<string,mixed>|null
	 */
	private static function closer( $html, $lower, $name, $from, $len, array &$memo ) {
		$key = 'closer:' . $name;
		if ( isset( $memo[ $key ] ) ) {
			list( $cached_from, $answer ) = $memo[ $key ];
			if ( $from >= $cached_from && ( null === $answer || $from <= $answer['at'] ) ) {
				return $answer;
			}
		}

		$needle = '</' . $name;
		$answer = null;
		$search = $from;
		while ( true ) {
			$at = strpos( $lower, $needle, $search );
			if ( false === $at ) {
				break;
			}
			$after = $at + strlen( $needle );
			if ( $after < $len && false !== strpos( " \t\n\r\f/>", $html[ $after ] ) ) {
				$tag = self::read_tag( $html, $after, $len, $memo );
				// A closing tag that never ends still closes the element.
				// Its own span is dropped up to where it gives out: the end,
				// when no `>` is left (nothing after can be a tag), or just
				// past an unclosed quote, so markup after it is kept.
				$answer = isset( $tag['fail'] )
					? array(
						'at'     => $at,
						'end'    => $tag['fail'] < $len ? $tag['fail'] + 1 : $len,
						'markup' => '',
					)
					: array(
						'at'     => $at,
						'end'    => $tag['end'],
						'markup' => substr( $html, $at, $after - $at ) . $tag['text'],
					);
				break;
			}
			$search = $at + 1;
		}

		$memo[ $key ] = array( $from, $answer );
		return $answer;
	}

	/**
	 * strpos() that remembers its last answer per needle, so the repeated
	 * forward searches of one scan stay linear overall: a search that found
	 * nothing from an offset finds nothing from any later one, and one that
	 * found a match answers every search starting between its start and that
	 * match.
	 *
	 * @param string              $haystack Haystack.
	 * @param string              $needle   Needle.
	 * @param int                 $from     Offset.
	 * @param array<string,mixed> $memo     Search cache shared by one scan.
	 * @return int|false
	 */
	private static function find( $haystack, $needle, $from, array &$memo ) {
		if ( $from > strlen( $haystack ) ) {
			return false;
		}
		$key = 'find:' . $needle;
		if ( isset( $memo[ $key ] ) ) {
			$cached = $memo[ $key ];
			if ( $from >= $cached[0] && ( false === $cached[1] || $from <= $cached[1] ) ) {
				return $cached[1];
			}
		}
		$at           = strpos( $haystack, $needle, $from );
		$memo[ $key ] = array( $from, $at );
		return $at;
	}

	/**
	 * Everything the candidate apply form prints, plus the standard form
	 * markup an extension may add to it, for wp_kses() wherever the form
	 * leaves the plugin: the [vakanssi_job_apply] shortcode, the job page's
	 * the_content append, the Elementor Apply widget and the CAPTCHA field.
	 *
	 * Built from what the renderers actually emit (ApplicationForm, the
	 * honeypot in SpamGuard, extra form fields, the Turnstile widget, which is
	 * a <div> carrying only `class` and `data-*` attributes), then widened to
	 * the ordinary, non-scripting attributes and elements an extension's own
	 * fields use through `vakanssi/intake/form_fields` (min/max/step, readonly,
	 * <datalist>, <optgroup>, responsive images and so on). The honeypot's
	 * `style` on its <div> and <label> survives because post markup gives
	 * every element WordPress's global attributes, `style` included, and the
	 * merge below keeps them; kses still filters each style property through
	 * safecss_filter_attr(), which drops some of them before WordPress 6.9.
	 *
	 * Never allowed: event-handler attributes, `formaction`, `srcdoc`, <script>,
	 * <style>, <iframe>, <object>, <embed>, custom elements, <use>.
	 *
	 * Elements that post markup already allows are extended, not replaced, so
	 * they keep WordPress's global attributes.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function apply_form() {
		// Given to every element below, on top of WordPress's own globals
		// (which already include aria-describedby, -hidden, -label, -labelledby,
		// -live, -controls, -current, -details and -expanded on post markup).
		$aria    = array(
			'aria-atomic'       => true,
			'aria-describedby'  => true,
			'aria-errormessage' => true,
			'aria-hidden'       => true,
			'aria-invalid'      => true,
			'aria-label'        => true,
			'aria-labelledby'   => true,
			'aria-required'     => true,
		);
		$common  = $aria + array(
			'class'  => true,
			'id'     => true,
			'data-*' => true,
		);
		$control = $common + array(
			'name'      => true,
			'required'  => true,
			'disabled'  => true,
			'autofocus' => true,
		);

		$extra = array(
			'div'      => $common,
			'form'     => $common + array(
				'method'       => true,
				'action'       => true,
				'enctype'      => true,
				'novalidate'   => true,
				'target'       => true,
				'name'         => true,
				'autocomplete' => true,
			),
			'input'    => $control + array(
				'type'         => true,
				'value'        => true,
				'checked'      => true,
				'placeholder'  => true,
				'maxlength'    => true,
				'minlength'    => true,
				'accept'       => true,
				'autocomplete' => true,
				'tabindex'     => true,
				'inputmode'    => true,
				'pattern'      => true,
				'multiple'     => true,
				'min'          => true,
				'max'          => true,
				'step'         => true,
				'size'         => true,
				'readonly'     => true,
				'list'         => true,
				// The apply form prints its email, phone and LinkedIn inputs dir="ltr".
				'dir'          => true,
			),
			'textarea' => $control + array(
				'rows'         => true,
				'cols'         => true,
				'maxlength'    => true,
				'minlength'    => true,
				'placeholder'  => true,
				'autocomplete' => true,
				'spellcheck'   => true,
				'wrap'         => true,
				'readonly'     => true,
			),
			'select'   => $control + array(
				'multiple'     => true,
				'size'         => true,
				'autocomplete' => true,
			),
			'option'   => array(
				'value'    => true,
				'selected' => true,
				'disabled' => true,
				'label'    => true,
				'class'    => true,
				// The careers team options are dir="auto" (Shortcodes).
				'dir'      => true,
			),
			'optgroup' => array(
				'label'    => true,
				'disabled' => true,
				'class'    => true,
			),
			'datalist' => $common,
			'fieldset' => $common + array(
				'role'     => true,
				'name'     => true,
				'disabled' => true,
			),
			'legend'   => $common,
			'label'    => $common + array( 'for' => true ),
			'button'   => $control + array(
				'type'           => true,
				'value'          => true,
				'aria-pressed'   => true,
				'form'           => true,
				'formnovalidate' => true,
			),
			'img'      => array(
				'srcset'   => true,
				'sizes'    => true,
				'decoding' => true,
			),
		);

		$allowed = self::rich();
		foreach ( $extra as $tag => $attrs ) {
			$allowed[ $tag ] = array_merge( isset( $allowed[ $tag ] ) ? $allowed[ $tag ] : array(), $attrs );
		}
		unset( $allowed['script'], $allowed['style'], $allowed['iframe'], $allowed['object'], $allowed['embed'], $allowed['use'] );

		// The extra ARIA states on every element an extension might use for a
		// live error or status line, not only the controls.
		foreach ( $allowed as $tag => $attrs ) {
			if ( is_array( $attrs ) ) {
				$allowed[ $tag ] = array_merge( $attrs, $aria );
			}
		}

		return $allowed;
	}

	/**
	 * Everything the careers jobs board prints, for wp_kses() where the board
	 * leaves the plugin: the [vakanssi_jobs] shortcode, the Jobs block, the
	 * Divi and Elementor jobs modules and the plugin's archive template.
	 *
	 * The board's command bar is a search input, two selects and a checkbox,
	 * so this starts from apply_form() rather than rich(). The only attribute
	 * the board needs beyond that is `aria-disabled` on the inert pagination
	 * arrow. The no-results line's `hidden` is one of WordPress's global
	 * attributes from 6.4 on, so it needs no entry here.
	 * tests/Integration/BoardKsesTest.php compares the fullest board with its
	 * kses'd copy; extend this list from what that test reports, not by guess.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function board() {
		$allowed = self::apply_form();

		$allowed['span']['aria-disabled'] = true;

		return $allowed;
	}

	/**
	 * Icons and post markup plus the small form controls the admin tables emit.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function form() {
		return array_merge(
			self::rich(),
			array(
				'form'   => array(
					'method'  => true,
					'action'  => true,
					'style'   => true,
					'class'   => true,
					'enctype' => true,
				),
				'input'  => array(
					'type'         => true,
					'name'         => true,
					'value'        => true,
					'id'           => true,
					'class'        => true,
					'style'        => true,
					'tabindex'     => true,
					'autocomplete' => true,
					'placeholder'  => true,
					'required'     => true,
					'checked'      => true,
					'aria-hidden'  => true,
					'aria-label'   => true,
				),
				'button' => array(
					'type'  => true,
					'class' => true,
					'name'  => true,
					'value' => true,
				),
				'label'  => array(
					'for'   => true,
					'class' => true,
				),
				'select' => array(
					'name'  => true,
					'id'    => true,
					'class' => true,
				),
				'option' => array(
					'value'    => true,
					'selected' => true,
					'class'    => true,
				),
			)
		);
	}
}
