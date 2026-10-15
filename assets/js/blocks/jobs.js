/**
 * "Job Listings" block editor UI (build-free, no JSX).
 *
 * A thin shell over the [vakanssi_jobs] shortcode: the front-end render happens in
 * PHP (JobsBlock::render). Here we only provide the inserter entry, a settings
 * sidebar, and department/location pickers fed by the localized term lists.
 *
 * @package Vakanssi
 */
( function ( blocks, blockEditor, components, element, i18n ) {
	'use strict';

	var el = element.createElement;
	var Fragment = element.Fragment;
	var __ = i18n.__;
	var sprintf = i18n.sprintf;
	var InspectorControls = blockEditor.InspectorControls;
	var useBlockProps = blockEditor.useBlockProps;
	var PanelBody = components.PanelBody;
	var RangeControl = components.RangeControl;
	var ToggleControl = components.ToggleControl;
	var SelectControl = components.SelectControl;
	var FormTokenField = components.FormTokenField;
	var Placeholder = components.Placeholder;

	var data = window.VakanssiJobsBlock || { departments: [], locations: [] };

	/**
	 * The command-bar controls, in the order the server renders them. Keep in
	 * step with Shortcodes::BAR_CONTROLS — the values are the contract.
	 */
	var BAR_CONTROLS = [
		{ value: 'search', label: __( 'Search box', 'vakanssi' ) },
		{ value: 'department', label: __( 'Team picker', 'vakanssi' ) },
		{ value: 'remote', label: __( 'Remote only toggle', 'vakanssi' ) },
		{ value: 'sort', label: __( 'Sort', 'vakanssi' ) }
	];

	/**
	 * A block saved before this setting existed has no `filterControls`, and
	 * `undefined` must read as "all of them" rather than "none" — otherwise
	 * opening an old post in the editor would silently empty its bar.
	 *
	 * @param {Object} attributes Block attributes.
	 * @return {Array} Selected control values.
	 */
	function barControls( attributes ) {
		return Array.isArray( attributes.filterControls )
			? attributes.filterControls
			: BAR_CONTROLS.map( function ( control ) {
				return control.value;
			} );
	}

	/**
	 * Build slug<->label lookups plus the full label list for a token field.
	 *
	 * `byLabel` is the reverse of a lossy mapping, so duplicate labels are not a
	 * cosmetic problem: FormTokenField hands back label STRINGS, and this map is
	 * what turns them into the slugs the block saves. Two terms sharing a label
	 * leave one entry, so touching the field rewrites one term's slug into the
	 * other's and drops the second, with both tokens still reading the same
	 * name. Both job taxonomies are hierarchical and WordPress only makes a term
	 * name unique among its siblings, so this is a shape real sites produce.
	 *
	 * JobsBlock::term_choices() qualifies a colliding name with its ancestors,
	 * which is what a site owner should see. This is the belt to that braces:
	 * anything still ambiguous by the time it reaches here (an older cached
	 * payload, a filtered term list) falls back to the slug, which is unique by
	 * definition. Correctness never depends on the label being pretty.
	 *
	 * @param {Array} items Localized [{label, value}] term list.
	 * @return {Object} { bySlug, byLabel, labels }.
	 */
	function buildMaps( items ) {
		var bySlug = {};
		var byLabel = {};
		var labels = [];
		var counts = {};

		( items || [] ).forEach( function ( item ) {
			counts[ item.label ] = ( counts[ item.label ] || 0 ) + 1;
		} );

		( items || [] ).forEach( function ( item ) {
			var label = counts[ item.label ] > 1
				? item.label + ' (' + item.value + ')'
				: item.label;

			bySlug[ item.value ] = label;
			byLabel[ label ] = item.value;
			labels.push( label );
		} );

		return { bySlug: bySlug, byLabel: byLabel, labels: labels };
	}

	var deptMaps = buildMaps( data.departments );
	var locMaps = buildMaps( data.locations );

	/**
	 * A FormTokenField that stores term slugs but displays term names.
	 *
	 * @param {string}   label    Field label.
	 * @param {Object}   maps     buildMaps() output for the taxonomy.
	 * @param {Array}    selected Currently selected slugs.
	 * @param {Function} onChange Receives the new array of slugs.
	 * @return {Object} React element.
	 */
	function termField( label, maps, selected, onChange ) {
		return el( FormTokenField, {
			label: label,
			value: ( selected || [] ).map( function ( slug ) {
				return maps.bySlug[ slug ] || slug;
			} ),
			suggestions: maps.labels,
			onChange: function ( tokens ) {
				onChange(
					tokens
						.map( function ( token ) {
							return maps.byLabel[ token ] || null;
						} )
						.filter( Boolean )
				);
			}
		} );
	}

	/**
	 * One-line summary of the current settings for the placeholder card.
	 *
	 * @param {Object} a Block attributes.
	 * @return {string} Summary text.
	 */
	function summarize( a ) {
		var parts = [];
		// With paging on, `limit` is a page size, not a cap — say which.
		parts.push(
			a.paginate
				? sprintf(
					/* translators: %d: number of roles shown per page. */
					__( '%d roles per page', 'vakanssi' ),
					a.limit
				)
				: sprintf(
					/* translators: %d: maximum number of roles shown. */
					__( 'Up to %d roles', 'vakanssi' ),
					a.limit
				)
		);
		parts.push( 'grid' === a.layout ? __( 'grid', 'vakanssi' ) : __( 'list', 'vakanssi' ) );
		if ( ! a.filters || ! barControls( a ).length ) {
			parts.push( __( 'filters off', 'vakanssi' ) );
		} else if ( barControls( a ).length === BAR_CONTROLS.length ) {
			parts.push( __( 'filters on', 'vakanssi' ) );
		} else {
			// Name the survivors: "filters on" would be a lie about a bar that
			// is only showing one of four controls. The labels are used as
			// translated — lowercasing them here would be wrong for German
			// nouns and would mangle a Turkish "I".
			parts.push(
				sprintf(
					/* translators: %s: list of enabled filter controls, already joined with the separator below. */
					__( 'filters: %s', 'vakanssi' ),
					BAR_CONTROLS.filter( function ( control ) {
						return -1 !== barControls( a ).indexOf( control.value );
					} )
						.map( function ( control ) {
							return control.label;
						} )
						/* translators: separator between filter-control names in the block summary. */
						.join( __( ', ', 'vakanssi' ) )
				)
			);
		}

		var names = ( a.department || [] )
			.map( function ( slug ) {
				return deptMaps.bySlug[ slug ] || slug;
			} )
			.concat(
				( a.location || [] ).map( function ( slug ) {
					return locMaps.bySlug[ slug ] || slug;
				} )
			);
		if ( names.length ) {
			parts.push( names.join( ', ' ) );
		}

		return parts.join( ' · ' );
	}

	blocks.registerBlockType( 'vakanssi/jobs', {
		edit: function ( props ) {
			var a = props.attributes;
			var set = props.setAttributes;
			var blockProps = useBlockProps();

			return el(
				Fragment,
				{},
				el(
					InspectorControls,
					{},
					el(
						PanelBody,
						{ title: __( 'Layout', 'vakanssi' ), initialOpen: true },
						el( SelectControl, {
							label: __( 'Layout', 'vakanssi' ),
							value: a.layout,
							options: [
								{ value: 'list', label: __( 'List', 'vakanssi' ) },
								{ value: 'grid', label: __( 'Grid', 'vakanssi' ) }
							],
							onChange: function ( value ) {
								set( { layout: value } );
							}
						} ),
						el( RangeControl, {
							label: a.paginate ? __( 'Roles per page', 'vakanssi' ) : __( 'Maximum roles', 'vakanssi' ),
							value: a.limit,
							min: 1,
							max: 100,
							onChange: function ( value ) {
								set( { limit: value } );
							}
						} ),
						el( ToggleControl, {
							label: __( 'Split into pages', 'vakanssi' ),
							help: __( 'Shows this many roles per page with page links. Turn off for a short teaser.', 'vakanssi' ),
							checked: a.paginate,
							onChange: function ( value ) {
								set( { paginate: value } );
							}
						} ),
						el( ToggleControl, {
							label: __( 'Show search & filters', 'vakanssi' ),
							checked: a.filters,
							onChange: function ( value ) {
								set( { filters: value } );
							}
						} ),
						// Which controls the bar shows. Only offered once the bar
						// itself is on, so the two settings can't disagree on
						// screen. Indented under a quiet caption because flush in
						// the list these read as four more siblings of "Show
						// search & filters" rather than as its children.
						// The team picker additionally needs more than one team
						// to exist, which only the server can know.
						a.filters &&
							el(
								'div',
								{
									className: 'vakanssi-jobs-block__subcontrols',
									// Indentation alone carries the hierarchy. No
									// literal colours: the sidebar follows the
									// admin colour scheme and the editor's dark
									// mode, and a hardcoded grey is wrong in both.
									style: {
										marginInlineStart: '12px',
										paddingInlineStart: '12px',
										marginBlockEnd: '16px',
										borderInlineStart: '1px solid currentColor',
										borderInlineStartColor: 'rgba(127, 127, 127, 0.3)'
									}
								},
								el(
									'p',
									{
										style: {
											margin: '0 0 4px',
											fontSize: '11px',
											fontWeight: 500,
											textTransform: 'uppercase',
											opacity: 0.7
										}
									},
									__( 'Filter controls', 'vakanssi' )
								),
								BAR_CONTROLS.map( function ( control ) {
									return el( ToggleControl, {
										key: control.value,
										label: control.label,
										checked: -1 !== barControls( a ).indexOf( control.value ),
										onChange: function ( value ) {
											set( {
												filterControls: BAR_CONTROLS.map( function ( c ) {
													return c.value;
												} ).filter( function ( c ) {
													var on = -1 !== barControls( a ).indexOf( c );
													return c === control.value ? value : on;
												} )
											} );
										}
									} );
								} )
							),
						el( ToggleControl, {
							label: __( 'Show location', 'vakanssi' ),
							checked: a.showLocation,
							onChange: function ( value ) {
								set( { showLocation: value } );
							}
						} ),
						el( ToggleControl, {
							label: __( 'Show employment type', 'vakanssi' ),
							checked: a.showType,
							onChange: function ( value ) {
								set( { showType: value } );
							}
						} )
					),
					el(
						PanelBody,
						{ title: __( 'Content', 'vakanssi' ), initialOpen: false },
						termField( __( 'Departments', 'vakanssi' ), deptMaps, a.department, function ( slugs ) {
							set( { department: slugs } );
						} ),
						termField( __( 'Locations', 'vakanssi' ), locMaps, a.location, function ( slugs ) {
							set( { location: slugs } );
						} ),
						el( SelectControl, {
							label: __( 'Sort by', 'vakanssi' ),
							value: a.orderby,
							options: [
								{ value: 'date', label: __( 'Date', 'vakanssi' ) },
								{ value: 'title', label: __( 'Title', 'vakanssi' ) },
								{ value: 'menu_order', label: __( 'Manual order', 'vakanssi' ) },
								{ value: 'rand', label: __( 'Random', 'vakanssi' ) }
							],
							onChange: function ( value ) {
								set( { orderby: value } );
							}
						} ),
						el( SelectControl, {
							label: __( 'Direction', 'vakanssi' ),
							value: a.order,
							options: [
								{ value: 'DESC', label: __( 'Newest / Z-A', 'vakanssi' ) },
								{ value: 'ASC', label: __( 'Oldest / A-Z', 'vakanssi' ) }
							],
							onChange: function ( value ) {
								set( { order: value } );
							}
						} ),
						el( ToggleControl, {
							label: __( 'Include expired roles', 'vakanssi' ),
							checked: a.includeExpired,
							onChange: function ( value ) {
								set( { includeExpired: value } );
							}
						} )
					)
				),
				el(
					'div',
					blockProps,
					el( Placeholder, {
						icon: 'businessperson',
						label: __( 'Job Listings', 'vakanssi' ),
						instructions: summarize( a )
					} )
				)
			);
		},
		save: function () {
			return null;
		}
	} );
}( window.wp.blocks, window.wp.blockEditor, window.wp.components, window.wp.element, window.wp.i18n ) );
