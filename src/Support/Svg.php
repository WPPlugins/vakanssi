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
	 * Elements whose tags are dropped, contents kept, from markup that is
	 * stored (repair_markup()). Post markup allows none of them, and
	 * WordPress 7.2's wp_kses() drops everything after a <noscript> or an
	 * unclosed one of the others.
	 */
	const UNWRAPPED_WHEN_STORED = array( 'noscript', 'template', 'noembed', 'noframes', 'xmp' );

	/**
	 * HTML elements that cannot be part of an <svg> or <math>. The first group
	 * is the HTML standard's: a browser closes the <svg> or <math> when it
	 * meets one. The second is the other HTML elements a browser draws nothing
	 * for inside one: it would swallow those (a <form> after an unclosed <svg>
	 * is not a form), so they close it here too. Not listed, because SVG has
	 * its own: <a>, <font>, <image>, <script>, <style>, <switch>, <title>.
	 * Space-separated.
	 */
	const NEVER_FOREIGN = 'b big blockquote body br center code dd div dl dt em embed h1 h2 h3 h4 h5 h6 head hr i img li listing menu meta nobr ol p pre ruby s small span strong strike sub sup table tt u ul var'
		. ' abbr acronym address applet area article aside audio base basefont bdi bdo bgsound button canvas caption cite col colgroup data datalist del details dfn dialog dir fieldset figcaption figure footer form frame frameset header hgroup html input ins kbd keygen label legend link main map mark marquee meter nav noindex object optgroup option output param picture progress q rb rp rt rtc samp search section select slot source summary tbody td textarea tfoot th thead time tr track video wbr';

	/**
	 * NEVER_FOREIGN as array keys, for lookup.
	 *
	 * @var array<string, bool>|null
	 */
	private static $never_foreign;

	/**
	 * SVG and MathML elements whose text is shown (or is a label).
	 */
	const FOREIGN_TEXT = array( 'text', 'tspan', 'textpath', 'title', 'desc', 'metadata', 'mi', 'mo', 'mn', 'ms', 'mtext', 'annotation', 'ci', 'cn', 'csymbol' );

	/**
	 * Tags dropped, text kept, inside an SVG <title> or <desc> or a MathML text
	 * element: WordPress 7.2's wp_kses() refuses any tag there, and losing the
	 * formatting is better than splitting the formula.
	 */
	const FORMATTING = array( 'abbr', 'b', 'bdi', 'bdo', 'br', 'code', 'em', 'i', 'malignmark', 'mark', 'mglyph', 's', 'small', 'span', 'strong', 'sub', 'sup', 'u', 'var', 'wbr' );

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
	 * wp_kses() up to WordPress 7.1 does not: it ends a tag at the first `>`
	 * even inside a quoted attribute value, and ends a comment at the first `>`
	 * once the comment spans a line. Handing it browser-shaped markup
	 * unchanged let a script body through as text
	 * (`<a title="<script>x()</script>">` printed `x()`). So everything
	 * wp_kses() could misread is either dropped, when a browser never shows
	 * it, or rewritten into the equivalent HTML both read alike:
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
	 * AND WHY IT BALANCES <svg> AND <math>. From WordPress 7.2, wp_kses()
	 * drops everything from an <svg> or <math> it finds malformed to the end
	 * of the input: one unclosed <path> in an extension's icon took the rest
	 * of the apply form, submit button included. So what is inside one always
	 * leaves here well formed:
	 *
	 * - a closing tag first closes the children still open inside it, and is
	 *   dropped when nothing it could close is open;
	 * - an HTML element (NEVER_FOREIGN), an <svg> inside a <math> or the other
	 *   way round, any element inside <foreignObject>, `</p>`, the closing tag
	 *   of an HTML element opened before the <svg>, and the end of the input
	 *   all close the <svg> or <math> first;
	 * - in one that never closes, so do text SVG and MathML would not show and
	 *   a link: that is the page's text, and wp_kses() drops an <svg> it does
	 *   not allow together with what is inside;
	 * - formatting tags (FORMATTING) inside an SVG <title> or <desc> or a
	 *   MathML text element are dropped, any other tag there closes it.
	 *
	 * Well-formed SVG and MathML come out unchanged, apart from the comments,
	 * CDATA sections and HTML in them. A <textarea> or <title> with no end
	 * loses its opening tag, as do <plaintext> (which has no end) and the
	 * elements above, because wp_kses() drops what follows those too.
	 *
	 * This runs on every fragment that contains a `<`: there is no shortcut
	 * on whether a removed element appears, because a comment or a `>`
	 * inside an attribute value is misread by wp_kses() on its own.
	 *
	 * KNOWN LIMITS. Nothing a browser would run is ever printed as code, but
	 * some complex or malformed shapes can show text that a browser would have
	 * hidden or treated as markup: HTML inside <foreignObject> (it moves out,
	 * after the <svg>), a <template> inside a <template>, a `</template>`
	 * inside a template's textarea or attribute, the legacy
	 * `<script><!-- document.write('<script…></script>') //--></script>`
	 * idiom, and a CDATA section that is not the first thing in a foreign
	 * <script>.
	 *
	 * One forward pass with a cursor; every search is cached for the scan, and
	 * regular expressions only read one tag's attributes, so the cost is
	 * linear in the input.
	 *
	 * @param string $html Markup.
	 * @return string
	 */
	public static function strip_unsafe_elements( $html ) {
		return self::scan( $html, false );
	}

	/**
	 * Prepare markup for wp_kses_post() when the result is STORED (an imported
	 * job description, a draft an AI assistant wrote): the same repairs as
	 * strip_unsafe_elements(), so WordPress 7.2 does not drop the text after a
	 * broken icon, while keeping what a stored post needs:
	 *
	 * - well-formed comments, because block delimiters and `<!--more-->` are
	 *   comments. A block delimiter closes an <svg> or <math> still open;
	 * - an <object>, which post markup allows for PDFs, and an <iframe> without
	 *   its (never shown) contents, for a site that allows iframes. Neither is
	 *   allowed HERE: wp_kses_post() still decides;
	 * - the contents of the elements in UNWRAPPED_WHEN_STORED;
	 * - the text a browser would hide after a missing quote (`<p class="a>`) or
	 *   a `<` with no `>` before the next one (`<ten people</p>`), unless a
	 *   quoted attribute comes first: a lost sentence is lost for good here.
	 *   wp_kses() kept both up to WordPress 7.1.
	 *
	 * This is not a filter. The result must still go through wp_kses_post().
	 *
	 * @param string $html Markup.
	 * @return string
	 */
	public static function repair_markup( $html ) {
		return self::scan( $html, true );
	}

	/**
	 * The scan behind strip_unsafe_elements() and repair_markup().
	 *
	 * @param string $html   Markup.
	 * @param bool   $stored Whether the result is stored (repair_markup()).
	 * @return string
	 */
	private static function scan( $html, $stored ) {
		$html = (string) $html;

		// No fast path on the presence of a removed element: a comment or a
		// `>` inside an attribute value is misread by wp_kses() on its own,
		// so every fragment with a tag in it gets the full scan.
		if ( false === strpos( $html, '<' ) ) {
			return $html;
		}

		// wp_kses() deletes these control characters before it reads a tag, so
		// `<sv\x01g>` would be an <svg> to it and not to this scan.
		$html  = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $html );
		$lower = strtolower( $html ); // Byte for byte, so offsets match $html.

		$len       = strlen( $html );
		$out       = '';
		$pos       = 0;
		$open      = array(); // Names open inside the current <svg>/<math>, that element first.
		$open_at   = array(); // Where in $html each of those opened.
		$count     = array(); // How many of each name are in $open, and (as `<name`) of each dropped FORMATTING tag.
		$html_open = array(); // How many of each HTML element are open outside it.
		$memo      = array();

		while ( $pos < $len ) {
			$lt   = strpos( $html, '<', $pos );
			$text = false === $lt ? substr( $html, $pos ) : substr( $html, $pos, $lt - $pos );
			if ( $open && '' !== trim( $text ) && self::is_page_text( $lower, $open, $open_at, $memo ) ) {
				$out .= self::close_foreign( $open, $open_at, $count );
			}
			$out .= $text;
			if ( false === $lt ) {
				break;
			}
			$pos  = $lt + 1;
			$next = $pos < $len ? $html[ $pos ] : '';

			// Comments and other markup declarations: never shown, dropped
			// (stored markup keeps a well-formed comment).
			if ( '!' === $next || '?' === $next ) {
				if ( $open && '<![CDATA[' === substr( $html, $lt, 9 ) ) {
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
				$is_comment = '<!--' === substr( $html, $lt, 4 );
				$end        = $is_comment
					? self::comment_end( $html, $lt, $memo )
					: self::through_gt( $html, $lt + 2, $memo );
				if ( null === $end ) {
					$end = $lt + ( $is_comment ? 4 : 2 );
				} elseif ( $stored && $is_comment && $end - $lt >= 7 && '-->' === substr( $html, $end - 3, 3 ) ) {
					$name_at = $lt + 4 + strspn( $html, " \t\n\r", $lt + 4 );
					if ( 'wp:' === substr( $html, $name_at, 3 ) || '/wp:' === substr( $html, $name_at, 4 ) ) {
						$out .= self::close_foreign( $open, $open_at, $count );
					}
					$out .= substr( $html, $lt, $end - $lt );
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
				if ( $open && self::is_page_text( $lower, $open, $open_at, $memo ) ) {
					$out .= self::close_foreign( $open, $open_at, $count );
				}
				$out .= '&lt;'; // Not a tag.
				continue;
			}

			if ( $stored ) {
				// `<ten people</p>`: no `>` before the next `<` or the end is
				// text, not a tag. Only a quote after `=` can hold either.
				$stop = $start + strcspn( $html, '<>"\'', $start );
				if ( $stop < $len && '<' !== $html[ $stop ] && '>' !== $html[ $stop ] && '=' !== substr( rtrim( substr( $html, $start, $stop - $start ) ), -1 ) ) {
					$stop += strcspn( $html, '<>', $stop );
				}
				if ( $stop >= $len || '<' === $html[ $stop ] ) {
					$out .= '&lt;';
					$pos  = $is_end ? $start - 1 : $start;
					continue;
				}
			}

			$name_len = strcspn( $html, " \t\n\r\f/>", $start );
			$name     = substr( $lower, $start, $name_len );
			$tag      = self::read_tag( $html, $start + $name_len, $len, $memo, $stored );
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

			// <plaintext> has no end: everything after it would be its text.
			if ( 'plaintext' === $name || ( $stored && in_array( $name, self::UNWRAPPED_WHEN_STORED, true ) ) ) {
				$pos = $tag_end;
				continue;
			}

			if ( $is_end ) {
				$pos = $tag_end;
				if ( $open ) {
					if ( ! empty( $count[ '<' . $name ] ) ) {
						--$count[ '<' . $name ]; // Its opening tag was dropped.
						continue;
					}
					if ( ! empty( $count[ $name ] ) ) {
						// Close the children left open inside it first.
						while ( end( $open ) !== $name ) {
							$child = array_pop( $open );
							array_pop( $open_at );
							--$count[ $child ];
							$out .= '</' . $child . '>';
						}
						array_pop( $open );
						array_pop( $open_at );
						--$count[ $name ];
						if ( ! $open ) {
							$count = array(); // Forget the FORMATTING tags left open in it.
						}
						$out .= $markup;
						continue;
					}
					if ( empty( $html_open[ $name ] ) && 'p' !== $name && 'br' !== $name ) {
						continue; // Closes nothing.
					}
					$out .= self::close_foreign( $open, $open_at, $count );
				}
				if ( ! empty( $html_open[ $name ] ) ) {
					--$html_open[ $name ];
				}
				$out .= $markup;
				continue;
			}

			$as_html = ! $open || self::in_integration_point( $open );

			if ( $stored && 'iframe' === $name ) {
				// Not closed, or `<iframe />`: what follows is the page's.
				$close = self::closes( $lower, $name, $lt, $memo ) ? self::closer( $html, $lower, $name, $tag_end, $len, $memo ) : null;
				$pos   = null === $close ? $tag_end : $close['end'];
				$out  .= self::close_foreign( $open, $open_at, $count ) . $markup . '</iframe>';
				continue;
			}

			if ( in_array( $name, self::STRIPPED_WITH_CONTENTS, true ) && ! ( $stored && 'object' === $name ) ) {
				if ( ! $as_html && $tag['self_closing'] ) {
					$pos = $tag_end; // `<script/>` in SVG is an empty element.
					continue;
				}
				$from = $tag_end;
				if ( 'script' === $name && ! $as_html ) {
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

			$pos = $tag_end;

			if ( $open ) {
				if ( 'annotation-xml' === $name && 'math' === $open[0] && preg_match( '/\bencoding\s*=\s*(?:"[^"]*(?:html|&)|\'[^\']*(?:html|&)|[^\s"\'>=]*(?:html|&))/i', $tag['text'] ) ) {
					continue; // Holds HTML (its encoding says so): only its contents are kept.
				}
				$last = count( $open ) - 1;
				if (
					$as_html && 'foreignobject' !== $open[ $last ] && in_array( $name, self::FORMATTING, true )
					&& self::closes( $lower, $open[ $last ], $open_at[ $last ], $memo )
				) {
					if ( 'br' === $name ) {
						$out .= ' '; // Or the words on either side would join.
					} elseif ( ! $tag['self_closing'] && 'wbr' !== $name ) {
						$count[ '<' . $name ] = isset( $count[ '<' . $name ] ) ? $count[ '<' . $name ] + 1 : 1;
					} elseif ( 'math' === $open[0] && ( 'mglyph' === $name || 'malignmark' === $name ) ) {
						$out .= $markup; // The two (empty) elements MathML text may contain.
					}
					continue;
				}
				if ( self::ends_foreign( $name, $tag, $open ) || ( 'a' === $name && ! self::closes( $lower, $open[0], $open_at[0], $memo ) ) ) {
					$out .= self::close_foreign( $open, $open_at, $count );
				}
			}

			if ( $open || 'svg' === $name || 'math' === $name ) {
				$out .= $markup;
				if ( ! $tag['self_closing'] ) {
					$open[]         = $name;
					$open_at[]      = $lt;
					$count[ $name ] = isset( $count[ $name ] ) ? $count[ $name ] + 1 : 1;
				}
				continue;
			}

			if ( in_array( $name, self::RCDATA_ELEMENTS, true ) ) {
				$close = self::closer( $html, $lower, $name, $tag_end, $len, $memo );
				// No closing tag: drop only the opening tag.
				if ( null !== $close ) {
					$out .= $markup . self::text( substr( $html, $tag_end, $close['at'] - $tag_end ) )
						. ( '' === $close['markup'] ? '</' . $name . '>' : $close['markup'] );
					$pos  = $close['end'];
				}
				continue;
			}

			$html_open[ $name ] = isset( $html_open[ $name ] ) ? $html_open[ $name ] + 1 : 1;
			$out               .= $markup;
		}

		return $out . self::close_foreign( $open, $open_at, $count );
	}

	/**
	 * Closing tags for everything open inside the current <svg>/<math>, that
	 * element included, and forget them. '' when there is none.
	 *
	 * @param string[]          $open    Open names, outermost first.
	 * @param int[]             $open_at Where each opened.
	 * @param array<string,int> $count   How many of each name are in $open.
	 * @return string
	 */
	private static function close_foreign( array &$open, array &$open_at, array &$count ) {
		$tags = '';
		while ( $open ) {
			$tags .= '</' . array_pop( $open ) . '>';
		}
		$open_at = array();
		$count   = array();
		return $tags;
	}

	/**
	 * Whether text at this point belongs to the page rather than to the open
	 * <svg>/<math>: that element never closes, and the text is not in a child
	 * that shows text and does close.
	 *
	 * @param string              $lower   strtolower( $html ).
	 * @param string[]            $open    Open names, outermost first. Not empty.
	 * @param int[]               $open_at Where each opened.
	 * @param array<string,mixed> $memo    Search cache shared by one scan.
	 * @return bool
	 */
	private static function is_page_text( $lower, array $open, array $open_at, array &$memo ) {
		if ( self::closes( $lower, $open[0], $open_at[0], $memo ) ) {
			return false;
		}
		$last = count( $open ) - 1;
		return ! in_array( $open[ $last ], self::FOREIGN_TEXT, true ) || ! self::closes( $lower, $open[ $last ], $open_at[ $last ], $memo );
	}

	/**
	 * Whether the $name element opened at $at has a closing tag of its own:
	 * each closing tag belongs to the nearest opening one before it. One pass
	 * per name, on the first question about it. It does not skip comments or
	 * attribute values, so a literal `<svg>` written in one can make the
	 * answer wrong. That only moves where the <svg> ends, never what
	 * wp_kses() allows.
	 *
	 * @param string              $lower strtolower( $html ).
	 * @param string              $name  Lower-case element name.
	 * @param int                 $at    Offset of its `<`.
	 * @param array<string,mixed> $memo  Search cache shared by one scan.
	 * @return bool
	 */
	private static function closes( $lower, $name, $at, array &$memo ) {
		$key = 'closes:' . $name;
		if ( ! isset( $memo[ $key ] ) ) {
			$closed  = array();
			$waiting = array();
			$size    = strlen( $name );
			$next    = 0;
			while ( false !== ( $found = strpos( $lower, $name, $next ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- a search loop.
				$next = $found + $size;
				if ( 0 === $found || 1 !== strspn( $lower, " \t\n\r\f/>", $next, 1 ) ) {
					continue;
				}
				if ( '<' === $lower[ $found - 1 ] ) {
					$gt = self::find( $lower, '>', $next, $memo );
					if ( false === $gt || '/' !== $lower[ $gt - 1 ] ) {
						$waiting[] = $found - 1;
					}
				} elseif ( $found > 1 && '</' === substr( $lower, $found - 2, 2 ) && $waiting ) {
					$closed[ array_pop( $waiting ) ] = true;
				}
			}
			$memo[ $key ] = $closed;
		}
		return isset( $memo[ $key ][ $at ] );
	}

	/**
	 * Whether the innermost open element holds HTML rather than SVG/MathML, so
	 * a tag inside it is read by HTML's rules.
	 *
	 * @param string[] $open Open names, outermost first. Not empty.
	 * @return bool
	 */
	private static function in_integration_point( array $open ) {
		$holders = 'svg' === $open[0]
			? array( 'title', 'desc', 'foreignobject' )
			: array( 'mi', 'mo', 'mn', 'ms', 'mtext' );
		return in_array( $open[ count( $open ) - 1 ], $holders, true );
	}

	/**
	 * Whether an opening tag cannot stay inside the current <svg>/<math>: a
	 * browser would close that element first, or WordPress 7.2's wp_kses()
	 * would drop it and everything after it.
	 *
	 * @param string              $name Lower-case element name.
	 * @param array<string,mixed> $tag  Its read_tag() result.
	 * @param string[]            $open Open names, outermost first. Not empty.
	 * @return bool
	 */
	private static function ends_foreign( $name, array $tag, array $open ) {
		if ( self::in_integration_point( $open ) ) {
			return true;
		}
		if ( 'font' === $name ) {
			// SVG has a <font> too; these attributes make it the HTML one.
			$names = preg_replace( '/"[^"]*"|\'[^\']*\'/', '""', $tag['text'] );
			return 1 === preg_match( '/[\s\/"](?:color|face|size)[\s\/>=]/i', (string) $names );
		}
		if ( ( 'svg' === $name && 'math' === $open[0] ) || ( 'math' === $name && 'svg' === $open[0] ) ) {
			return true;
		}
		if ( null === self::$never_foreign ) {
			self::$never_foreign = array_fill_keys( explode( ' ', self::NEVER_FOREIGN ), true );
		}
		return isset( self::$never_foreign[ $name ] );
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
	 * `<` or `>` inside a value rewritten as a character reference,
	 * 'self_closing' => whether it ends in `/>` )`, or
	 * `array( 'fail' => offset )` for a tag that never ends: no `>` ahead, or
	 * a quote that never closes (the offset is how far it reaches).
	 *
	 * @param string              $html Markup.
	 * @param int                 $p    Offset just past the tag name.
	 * @param int                 $len  strlen( $html ).
	 * @param array<string,mixed> $memo Search cache shared by one scan.
	 * @param bool                $keep Read a missing closing quote as a
	 *                                  mistake: end the tag at the next `>`,
	 *                                  without that attribute, instead of
	 *                                  taking the text up to the next quote.
	 * @return array<string,mixed>
	 */
	private static function read_tag( $html, $p, $len, array &$memo, $keep = false ) {
		// Common case: no quote and no stray `<` before the next `>`, and no
		// `/` before it that may belong to an unquoted value (`<path d=x/>`).
		$span = strcspn( $html, '>"\'<', $p );
		if ( $p + $span < $len && '>' === $html[ $p + $span ] ) {
			$slash = $span > 0 && '/' === $html[ $p + $span - 1 ];
			if ( ! $slash || strcspn( $html, '=', $p, $span ) === $span ) {
				return array(
					'end'          => $p + $span + 1,
					'text'         => substr( $html, $p, $span + 1 ),
					'self_closing' => $slash,
				);
			}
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
					'end'          => $p + 1,
					'text'         => $text . '>',
					'self_closing' => $ws > 0 && '/' === $html[ $p - 1 ],
				);
			}
			// Attribute name (at least one byte, so the cursor always moves).
			$sound = strlen( $text ); // Before this attribute.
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
					// The next quote opens another value (`=" z"`), or no tag goes
					// on after it: it does not close this one.
					$opens = false !== $closing && '=' === $html[ $closing - 1 ];
					if ( $keep && ( false === $closing || $opens || ( $closing + 1 < $len && 0 === strspn( $html, " \t\n\r\f/>", $closing + 1, 1 ) ) ) ) {
						$gt = self::find( $html, '>', $p + 1, $memo );
						if ( false !== $gt && ( false === $closing || $gt < $closing ) ) {
							return array(
								'end'          => $gt + 1,
								'text'         => rtrim( substr( $text, 0, $sound ) ) . '>',
								'self_closing' => false,
							);
						}
					}
					if ( false === $closing ) {
						return array( 'fail' => $p );
					}
					$text .= $quote . self::text( substr( $html, $p + 1, $closing - $p - 1 ) ) . $quote;
					$p     = $closing + 1;
				} else {
					$v     = strcspn( $html, " \t\n\r\f>", $p );
					$value = self::text( substr( $html, $p, $v ) );
					$p    += $v;
					// Quoted when it ends in the `/` of a `/>`, which would
					// otherwise read as a self-closing tag.
					$text .= '/' === substr( $value, -1 ) && $p < $len && '>' === $html[ $p ]
						? '"' . str_replace( '"', '&quot;', $value ) . '"'
						: $value;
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
