<?php
/**
 * Shared view helpers for the redesigned Settings screen (Direction C — cards,
 * split rows, toggles, sticky save bar).
 *
 * These emit the card/grid markup that wraps the existing Settings-API field
 * callbacks, so every tab shares one visual language without each page
 * re-implementing the layout. All methods echo; dynamic values are escaped,
 * inline SVG icons are hardcoded markup from {@see self::$paths}, never built
 * from user input.
 *
 * @package Vakanssi\Admin
 */

namespace Vakanssi\Admin;

use Vakanssi\Support\Svg;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Static markup helpers for the settings cards.
 */
class SettingsUi {

	/**
	 * Inline, theme-aware SVG icons (stroke uses currentColor). Keyed by a short
	 * name; unknown names return an empty string.
	 *
	 * @var array<string, string>
	 */
	private static $paths = array(
		'building'  => '<rect x="4" y="2" width="16" height="20" rx="2"/><path d="M9 22v-4h6v4M8 6h.01M12 6h.01M16 6h.01M8 10h.01M12 10h.01M16 10h.01M8 14h.01M12 14h.01M16 14h.01"/>',
		'briefcase' => '<rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>',
		'file'      => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M16 13H8M16 17H8M10 9H8"/>',
		'shield'    => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
		'search'    => '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
		'doc'       => '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7z"/><path d="M14 2v5h5"/>',
		'clock'     => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
		'link'      => '<path d="M10 13a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-1 1"/><path d="M14 11a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l1-1"/>',
		'palette'   => '<circle cx="13.5" cy="6.5" r="1.5"/><circle cx="17.5" cy="10.5" r="1.5"/><circle cx="8.5" cy="7.5" r="1.5"/><circle cx="6.5" cy="12.5" r="1.5"/><path d="M12 2a10 10 0 0 0 0 20 2.5 2.5 0 0 0 2.5-2.5c0-.7-.3-1.3-.7-1.8-.4-.5-.7-1.1-.7-1.7A2.5 2.5 0 0 1 15.5 14H18a4 4 0 0 0 4-4 8 8 0 0 0-8-8z"/>',
		'mail'      => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="m2 7 10 6 10-6"/>',
		'inbox'     => '<path d="M22 12h-6l-2 3h-4l-2-3H2"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/>',
		'calendar'  => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
		'clipboard' => '<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="m9 14 2 2 4-4"/>',
		'columns'   => '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M9 3v18M15 3v18"/>',
		'trash'     => '<path d="M3 6h18"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M10 11v6M14 11v6"/>',
		'plug'      => '<path d="M12 22v-5M9 8V2M15 8V2M18 8H6v4a6 6 0 0 0 12 0z"/>',
		'grid'      => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/>',
		'gear'      => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
		'chart'     => '<path d="M3 3v18h18"/><path d="M7 15l3-3 3 2 5-6"/>',
		'lock'      => '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
		'check'     => '<path d="M20 6 9 17l-5-5"/>',
		'chev'      => '<path d="m9 18 6-6-6-6"/>',
		'info'      => '<circle cx="12" cy="12" r="9"/><path d="M12 16v-4M12 8h.01"/>',
		'external'  => '<path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>',
	);

	/**
	 * Build a card header action from a descriptor.
	 *
	 * Callers used to hand in ready-made HTML, which meant an unescaped variable
	 * at the output point and a promise, in a comment, that every caller had
	 * escaped it. Callers now hand in values instead, so this class controls
	 * every piece of markup it emits and escapes each one at output: text with
	 * esc_html(), the icon with wp_kses( …, Svg::icons() ).
	 *
	 * kses lowercases the icon's `viewBox` attribute to `viewbox`; HTML5's
	 * "adjust SVG attributes" step maps it back when the parser builds the
	 * element, so scaling is unaffected. Verified in Chrome against a 24x24
	 * icon in a 32px box.
	 *
	 * Descriptor keys: `type` (badge|button|chip), `text` (required), `tone`
	 * (badge: ok|warn|neutral), `icon` (an {@see icon()} key), `href` (button),
	 * `small` (button).
	 *
	 * @param array<int, array<string, mixed>> $actions Ordered descriptors.
	 * @return void
	 */
	public static function render_actions( array $actions ) {
		if ( array() === $actions ) {
			return;
		}

		echo '<span class="hp-set-card__action">';

		foreach ( $actions as $index => $action ) {
			$text = isset( $action['text'] ) ? (string) $action['text'] : '';
			if ( '' === $text ) {
				continue;
			}
			if ( $index > 0 ) {
				echo ' ';
			}

			$type = isset( $action['type'] ) ? (string) $action['type'] : 'badge';
			$icon = isset( $action['icon'] ) ? (string) $action['icon'] : '';

			if ( 'button' === $type ) {
				printf(
					'<a href="%s" class="button %s">%s</a>',
					esc_url( isset( $action['href'] ) ? (string) $action['href'] : '' ),
					esc_attr( ! empty( $action['small'] ) ? 'button-small' : 'button-primary' ),
					esc_html( $text )
				);
				continue;
			}

			$class = 'chip' === $type
				? 'vakanssi-scope-chip'
				: 'hp-set-badge is-' . ( isset( $action['tone'] ) ? (string) $action['tone'] : 'neutral' );

			printf( '<span class="%s">', esc_attr( $class ) );
			if ( '' !== $icon ) {
				echo wp_kses( self::icon( $icon ), Svg::icons() );
			}
			echo esc_html( $text ) . '</span>';
		}

		echo '</span>';
	}

	/**
	 * Return a static inline SVG icon string built from a hardcoded path in
	 * {@see self::$paths}, or '' for an unknown name. Never built from user input.
	 *
	 * @param string $name Icon key.
	 * @return string
	 */
	public static function icon( $name ) {
		if ( ! isset( self::$paths[ $name ] ) ) {
			return '';
		}
		return '<svg class="hp-set-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . self::$paths[ $name ] . '</svg>';
	}

	/**
	 * Open the responsive card grid.
	 *
	 * @param string $mods Extra modifier classes (space separated).
	 * @return void
	 */
	public static function grid_open( $mods = '' ) {
		printf( '<div class="hp-set-grid %s">', esc_attr( $mods ) );
	}

	/**
	 * Close the card grid.
	 *
	 * @return void
	 */
	public static function grid_close() {
		echo '</div>';
	}

	/**
	 * Open a settings card with an icon header.
	 *
	 * @param string                           $icon  Icon key (see icon()).
	 * @param string                           $title Card title.
	 * @param string                           $desc  One-line description.
	 * @param string                           $mods        Extra modifier classes on the card (e.g. 'is-wide is-danger').
	 * @param array<int, array<string, mixed>> $actions Optional right-aligned header actions; see render_actions().
	 * @param string                           $anchor      Optional locale-stable slug; renders as id="card-<slug>"
	 *                                                      so docs and support can deep-link the card
	 *                                                      (e.g. ?tab=general#card-retention).
	 * @param string                           $docs        Optional docs path for a "Learn more" header link
	 *                                                      (see vakanssi_docs_url()), e.g. 'guide/emails#branding'.
	 * @return void
	 */
	public static function card_open( $icon, $title, $desc, $mods = '', $actions = array(), $anchor = '', $docs = '' ) {
		$icon_class = 'hp-set-card__icon';
		if ( false !== strpos( $mods, 'is-danger' ) ) {
			$icon_class .= ' is-danger';
		}
		printf(
			'<section class="hp-set-card %s"%s>',
			esc_attr( $mods ),
			'' !== $anchor ? ' id="card-' . esc_attr( $anchor ) . '"' : ''
		);
		echo '<header class="hp-set-card__head">';
		printf(
			'<span class="%s">%s</span>',
			esc_attr( $icon_class ),
			wp_kses( self::icon( $icon ), Svg::icons() )
		);
		echo '<span class="hp-set-card__meta">';
		printf( '<h2 class="hp-set-card__title">%s</h2>', esc_html( $title ) );
		if ( '' !== $desc ) {
			printf( '<p class="hp-set-card__desc">%s</p>', esc_html( $desc ) );
		}
		echo '</span>';
		if ( '' !== $docs ) {
			printf(
				'<a class="hp-set-card__docs" href="%s" target="_blank" rel="noopener noreferrer">%s<span class="screen-reader-text">%s</span>%s</a>',
				esc_url( vakanssi_docs_url( $docs ) ),
				esc_html__( 'Learn more', 'vakanssi' ),
				/* translators: %s: settings card title. Screen-reader continuation of the visible "Learn more" docs link. */
				esc_html( sprintf( __( 'about %s (opens in a new tab)', 'vakanssi' ), $title ) ),
				wp_kses( self::icon( 'external' ), Svg::icons() )
			);
		}
		self::render_actions( is_array( $actions ) ? $actions : array() );
		echo '</header>';
		echo '<div class="hp-set-card__body">';
	}

	/**
	 * Close a settings card.
	 *
	 * @return void
	 */
	public static function card_close() {
		echo '</div></section>';
	}

	/**
	 * Render one split field row (label | control) and invoke the control
	 * callback to emit the input markup.
	 *
	 * @param string   $label   Field label (left column).
	 * @param callable $control Callback that echoes the control markup.
	 * @param string   $mods    Modifiers: 'is-toggle' (checkbox → switch), 'is-stack' (label above control).
	 * @param string   $for     Optional id of the row's single labelable control;
	 *                          when given, the row label becomes a real <label for>
	 *                          so the control has an accessible name. Leave empty
	 *                          for rows whose control wraps its own <label>
	 *                          (checkboxes/toggles) or has no single input
	 *                          (media picker, fieldsets).
	 * @return void
	 */
	public static function row( $label, callable $control, $mods = '', $for = '' ) {
		printf( '<div class="hp-set-frow %s">', esc_attr( $mods ) );
		if ( '' !== $for ) {
			printf( '<label class="hp-set-frow__label" for="%s">%s</label>', esc_attr( $for ), esc_html( $label ) );
		} else {
			printf( '<div class="hp-set-frow__label">%s</div>', esc_html( $label ) );
		}
		echo '<div class="hp-set-frow__control">';
		call_user_func( $control );
		echo '</div></div>';
	}

	/**
	 * Open a pair: two rows set side by side in one band instead of stacked
	 * full width.
	 *
	 * For settings whose control is small (a number, a toggle) and whose label
	 * is short, a full-width row spends the whole card on a 60px input and puts
	 * two related choices far apart. Pairing them keeps both in one glance.
	 *
	 * Rows inside a pair render their label ABOVE the control. Half a card is
	 * too narrow for the 30/70 split to hold: the label column would fall to
	 * its 128px floor and wrap a label like "Maximum CV file size" onto two
	 * lines. The pair falls back to ordinary stacked rows below 1000px.
	 *
	 * Wrap TWO rows by default. Pass 'is-trio' to wrap THREE (a checklist, a
	 * number and a toggle, say): the band becomes three equal columns from
	 * 1000px and stacks below it. Any other count silently lands in a second
	 * grid line instead of erroring, so match the modifier to the row count.
	 *
	 * @param string $mods Optional extra classes ('is-trio' for three rows).
	 * @return void
	 */
	public static function pair_open( $mods = '' ) {
		printf( '<div class="hp-set-fpair %s">', esc_attr( $mods ) );
	}

	/**
	 * Close a pair opened with {@see self::pair_open()}.
	 *
	 * @return void
	 */
	public static function pair_close() {
		echo '</div>';
	}

	/**
	 * A merge-tag list: each tag beside what it fills in. Printed, not hidden
	 * in a `title` tooltip, which waits about a second, is invisible to touch,
	 * and held the only warning that two tags are blank in candidate emails.
	 *
	 * @param array<string, string> $tags Tag (without braces) => what it fills in.
	 * @return void
	 */
	public static function merge_tags( array $tags ) {
		echo '<dl class="hp-set-tags">';
		foreach ( $tags as $tag => $description ) {
			printf( '<dt><code>{%s}</code></dt><dd>%s</dd>', esc_html( $tag ), esc_html( $description ) );
		}
		echo '</dl>';
	}

	/**
	 * Render the sticky save bar with a primary submit button. Call inside the form.
	 *
	 * @param string $note Optional status note shown on the left; defaults to a
	 *                     reminder that each tab saves only its own settings.
	 * @return void
	 */
	public static function savebar( $note = '' ) {
		if ( '' === $note ) {
			$note = __( 'Saves this tab only; other tabs are untouched.', 'vakanssi' );
		}
		echo '<div class="hp-set-savebar">';
		printf( '<span class="hp-set-savebar__note">%s</span>', esc_html( $note ) );
		echo '<span class="hp-set-savebar__action">';
		submit_button( __( 'Save changes', 'vakanssi' ), 'primary', 'submit', false );
		echo '</span></div>';
	}
}
