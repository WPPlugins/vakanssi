<?php
/**
 * The page layout a block theme ships, read for the plugin's own templates.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads two things from the active block theme's own `templates/page.html`:
 * the space its page template leaves above the title (the main group's top
 * margin, plus the top padding of the groups around the title and any spacer
 * in front of it) and how it prints a page title (the post-title block's
 * attributes).
 *
 * The plugin's block templates (the careers page, the jobs archive, the single
 * job) are its own markup, so they used to start flush under the header and
 * print a bare title wherever the theme's pages do not: on Twenty Twenty-Five
 * a job's title sat 121px higher than the careers page's title and every
 * post's. Borrowing those two settings from the theme's page template puts a
 * job page, the careers page and the theme's own pages on one line, on any
 * block theme, without a rule per theme.
 *
 * Only the theme's FILE is read (the child theme's first), never a copy the
 * site owner edited in the Site Editor: this runs while templates register on
 * `init`, and a template stored in the database would cost a query on every
 * request. A page template built from a pattern (Ollie's) is read through the
 * pattern. A theme with no page template gives nothing, and the templates
 * keep their plain markup.
 */
final class BlockThemePage {

	/**
	 * Post-title attributes worth carrying over: how the title is aligned,
	 * sized and spaced. Never its className (the plugin sets its own) or its
	 * level (always 1 here).
	 */
	const TITLE_KEYS = array( 'textAlign', 'align', 'fontSize', 'fontFamily', 'style' );

	/**
	 * Read once per request.
	 *
	 * @var array{margin_top: string, space_above: string[], title: array<string, mixed>}|null
	 */
	private static $shape = null;

	/**
	 * What the theme's page template puts above and on its title.
	 *
	 * @return array{margin_top: string, space_above: string[], title: array<string, mixed>}
	 *         `margin_top`: the main group's top margin as stored in block
	 *         attributes ('' when none). `space_above`: CSS values for the rest
	 *         of the space between the main group's top edge and the title (the
	 *         top padding of every group the title sits in, and the height of
	 *         any spacer block in front of it). `title`: the post-title
	 *         attributes to carry over (empty when none).
	 */
	public static function shape() {
		if ( null !== self::$shape ) {
			return self::$shape;
		}

		self::$shape = array(
			'margin_top'  => '',
			'space_above' => array(),
			'title'       => array(),
		);

		$file = get_theme_file_path( 'templates/page.html' );
		if ( ! is_string( $file ) || ! is_readable( $file ) ) {
			return self::$shape;
		}

		$markup = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local theme template file, read the way core reads it in _build_block_template_result_from_file().
		$path   = self::path_to_title( self::expand( parse_blocks( $markup ), 0 ) );
		if ( array() === $path ) {
			return self::$shape;
		}

		$in_main = false;
		foreach ( $path as $step ) {
			foreach ( $step['before'] as $sibling ) {
				if ( $in_main && 'core/spacer' === $sibling['blockName'] && isset( $sibling['attrs']['height'] ) ) {
					$height = $sibling['attrs']['height'];
					self::add_space( is_numeric( $height ) ? (int) $height . 'px' : (string) $height );
					// The layout's block gap separates the spacer from the
					// title (Twenty Twenty-Four).
					self::$shape['space_above'][] = 'var(--wp--style--block-gap, 0px)';
				}
			}

			$block = $step['block'];
			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
			if ( 'core/group' === $block['blockName'] ) {
				$is_main = ! $in_main && isset( $attrs['tagName'] ) && 'main' === $attrs['tagName'];
				if ( $is_main ) {
					$in_main = true;
					$top     = isset( $attrs['style']['spacing']['margin']['top'] ) ? $attrs['style']['spacing']['margin']['top'] : '';
					if ( is_string( $top ) && '' !== self::css_value( $top ) ) {
						self::$shape['margin_top'] = $top;
					}
				} elseif ( $in_main && isset( $attrs['style']['spacing']['margin']['top'] ) ) {
					self::add_space( (string) $attrs['style']['spacing']['margin']['top'] );
				}
				if ( $in_main && isset( $attrs['style']['spacing']['padding']['top'] ) ) {
					self::add_space( (string) $attrs['style']['spacing']['padding']['top'] );
				}
			}

			if ( 'core/post-title' === $block['blockName'] ) {
				self::$shape['title'] = array_intersect_key( $attrs, array_flip( self::TITLE_KEYS ) );
			}
		}

		return self::$shape;
	}

	/**
	 * Forget the cached shape. For tests that switch the theme mid-process.
	 *
	 * @return void
	 */
	public static function reset() {
		self::$shape = null;
	}

	/**
	 * A stored spacing value as CSS, or '' when there is none or it is not a
	 * value that is safe to print in a style attribute.
	 *
	 * @param string $value Stored value: a preset reference
	 *                      (`var:preset|spacing|60`) or a CSS length.
	 * @return string
	 */
	public static function css_value( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		if ( '0' === $value ) {
			// Stated on purpose: a theme cancels the gap WordPress puts
			// between the header and the main group this way (Ollie).
			return '0';
		}

		if ( preg_match( '/^var:preset\|([a-z0-9-]+)\|([a-z0-9-]+)$/', $value, $m ) ) {
			return 'var(--wp--preset--' . $m[1] . '--' . $m[2] . ')';
		}

		// Anything else is one length expression (2rem, calc(...), var(...)):
		// no second declaration, no url(), no quotes or markup. It must then
		// survive core's own style-attribute filter whole.
		if ( ! preg_match( '/^[a-z0-9\s.%+*\/(),-]+$/i', $value ) || preg_match( '/url\s*\(|expression\s*\(/i', $value ) ) {
			return '';
		}
		$filtered = safecss_filter_attr( 'margin-top:' . $value );

		return ( 'margin-top:' . $value ) === $filtered ? $value : '';
	}

	/**
	 * Record one more piece of the space above the title.
	 *
	 * @param string $value Stored spacing value.
	 * @return void
	 */
	private static function add_space( $value ) {
		$css = self::css_value( $value );
		if ( '' !== $css && '0' !== $css ) {
			self::$shape['space_above'][] = $css;
		}
	}

	/**
	 * Replace each pattern block with the blocks it holds, as a page template
	 * built from a pattern (Ollie's) renders them. Three levels at most.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param int                              $depth  Nesting so far.
	 * @return array<int, array<string, mixed>>
	 */
	private static function expand( array $blocks, $depth ) {
		$out = array();
		foreach ( $blocks as $block ) {
			$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
			if ( 'core/pattern' === $name ) {
				$slug    = isset( $block['attrs']['slug'] ) ? (string) $block['attrs']['slug'] : '';
				$pattern = ( $depth < 3 && '' !== $slug ) ? \WP_Block_Patterns_Registry::get_instance()->get_registered( $slug ) : null;
				if ( is_array( $pattern ) && isset( $pattern['content'] ) ) {
					$out = array_merge( $out, self::expand( parse_blocks( (string) $pattern['content'] ), $depth + 1 ) );
				}
				continue;
			}
			if ( '' === $name ) {
				continue; // Whitespace between blocks.
			}
			$block['blockName'] = $name;
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = self::expand( $block['innerBlocks'], $depth );
			}
			$out[] = $block;
		}

		return $out;
	}

	/**
	 * The chain of blocks from the top of the template down to the first
	 * post-title, with the blocks in front of each link.
	 *
	 * @param array<int, array<string, mixed>> $blocks Expanded blocks.
	 * @return array<int, array{before: array<int, array<string, mixed>>, block: array<string, mixed>}>
	 *         Empty when the template prints no post title.
	 */
	private static function path_to_title( array $blocks ) {
		foreach ( $blocks as $i => $block ) {
			if ( 'core/post-title' === $block['blockName'] ) {
				return array(
					array(
						'before' => array_slice( $blocks, 0, $i ),
						'block'  => $block,
					),
				);
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$below = self::path_to_title( $block['innerBlocks'] );
				if ( array() !== $below ) {
					array_unshift(
						$below,
						array(
							'before' => array_slice( $blocks, 0, $i ),
							'block'  => $block,
						)
					);
					return $below;
				}
			}
		}

		return array();
	}

	/**
	 * The opening of a constrained main group carrying the theme's top margin.
	 *
	 * The core/group block is static, so the margin has to appear twice: in the
	 * attribute JSON (what the Site Editor reads) and as the inline style the
	 * block's save() would print (what the front end shows). Both come from the
	 * same value, so the block validates.
	 *
	 * @param string $class  Class for the group (the plugin's wrapper hook).
	 * @param string $anchor The group's id.
	 * @return string Serialized block-comment opener plus the <main> tag.
	 */
	public static function main_open( $class, $anchor ) {
		$shape   = self::shape();
		$attrs   = array(
			'tagName'   => 'main',
			'className' => $class,
			'anchor'    => $anchor,
		);
		$spacing = array();
		$css     = array();
		if ( '' !== $shape['margin_top'] ) {
			$spacing['margin'] = array( 'top' => $shape['margin_top'] );
			$css[]             = 'margin-top:' . self::css_value( $shape['margin_top'] );
		}
		if ( array() !== $shape['space_above'] ) {
			// One value as it is; several summed, the way they stack in the
			// theme's own template.
			$padding            = 1 === count( $shape['space_above'] ) ? $shape['space_above'][0] : 'calc(' . implode( ' + ', $shape['space_above'] ) . ')';
			$spacing['padding'] = array( 'top' => $padding );
			$css[]              = 'padding-top:' . $padding;
		}
		$style = '';
		if ( array() !== $spacing ) {
			$attrs['style'] = array( 'spacing' => $spacing );
			$style          = ' style="' . esc_attr( implode( ';', $css ) ) . '"';
		}
		$attrs['layout'] = array( 'type' => 'constrained' );

		return '<!-- wp:group ' . serialize_block_attributes( $attrs ) . ' -->'
			. '<main class="wp-block-group ' . esc_attr( $class ) . '" id="' . esc_attr( $anchor ) . '"' . $style . '>';
	}

	/**
	 * A post-title block that prints the title the way the theme's pages do.
	 *
	 * @param array<string, mixed> $own Attributes the plugin sets (level,
	 *                                  className); these win over the theme's.
	 * @return string Serialized block.
	 */
	public static function post_title( array $own ) {
		$attrs = array_merge( self::shape()['title'], $own );

		// serialize_block_attributes() escapes what a comment cannot hold, such as
		// the `--` in a theme's `var(--wp--custom--spacing--medium)`.
		return '<!-- wp:post-title ' . serialize_block_attributes( $attrs ) . ' /-->';
	}
}
