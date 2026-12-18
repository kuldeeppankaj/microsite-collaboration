/**
 * Site Search - editor script.
 *
 * Build-free, like the other child theme blocks: elements are created with
 * wp.element.createElement (aliased to h), so no JSX or npm step is involved.
 *
 * The editor draws a static preview rather than server rendering, because the
 * block hides itself from logged out visitors and the live results depend on who
 * is asking - neither of which a template-level render can represent.
 */
( function( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var registerBlockType = wp.blocks.registerBlockType;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useSelect = wp.data.useSelect;
	var __ = wp.i18n.__;

	var PanelBody = wp.components.PanelBody;
	var TextControl = wp.components.TextControl;
	var ToggleControl = wp.components.ToggleControl;
	var RangeControl = wp.components.RangeControl;

	function h() {
		return el.apply( null, arguments );
	}

	registerBlockType( 'knowall-child/site-search', {
		edit: function( props ) {
			var attributes = props.attributes;
			var setAttributes = props.setAttributes;
			var clientId = props.clientId;

			var blockProps = useBlockProps( { className: 'site-search' } );

			if ( ! attributes.blockId && clientId ) {
				setAttributes( { blockId: 'site-search-' + clientId.slice( 0, 8 ) } );
			}

			/**
			 * The post types the preview lists in its filter.
			 *
			 * getPostTypes() resolves to an array, but returns undefined on the
			 * first render before the request completes - and some WordPress
			 * versions hand back an object keyed by slug rather than an array.
			 * Both cases have to be handled, because an unguarded .filter() here
			 * throws and the throw happens before registerBlockType() runs,
			 * which removes the block from the inserter entirely.
			 */
			var types = useSelect( function( select ) {
				var core = select( 'core' );

				if ( ! core || typeof core.getPostTypes !== 'function' ) {
					return [];
				}

				var all = core.getPostTypes( { per_page: -1 } );

				if ( ! all ) {
					return [];
				}

				// normalise an object-keyed response to an array
				var list = Array.isArray( all ) ? all : Object.keys( all ).map( function( key ) {
					return all[ key ];
				} );

				return list.filter( function( type ) {
					return type &&
						type.viewable &&
						type.slug !== 'attachment' &&
						type.slug !== 'ht_ai_search_training_log';
				} );
			}, [] );

			var inspector = h(
				InspectorControls,
				null,
				h(
					PanelBody,
					{ title: __( 'Search box', 'knowall-child' ), initialOpen: true },
					h( TextControl, {
						label: __( 'Placeholder', 'knowall-child' ),
						value: attributes.inputplaceholder,
						onChange: function( value ) {
							setAttributes( { inputplaceholder: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					h( ToggleControl, {
						label: __( 'Show search icon', 'knowall-child' ),
						checked: attributes.displaysearchicon,
						onChange: function( value ) {
							setAttributes( { displaysearchicon: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					h( ToggleControl, {
						label: __( 'Show content type filter', 'knowall-child' ),
						help: __( 'Adds a dropdown to narrow results to one post type. Hidden on small screens.', 'knowall-child' ),
						checked: attributes.displaytypefilter,
						onChange: function( value ) {
							setAttributes( { displaytypefilter: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					attributes.displaytypefilter && h( TextControl, {
						label: __( 'Filter placeholder', 'knowall-child' ),
						value: attributes.typeplaceholder,
						onChange: function( value ) {
							setAttributes( { typeplaceholder: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					h( RangeControl, {
						label: __( 'Characters before searching', 'knowall-child' ),
						value: attributes.searchTriggerLength,
						onChange: function( value ) {
							setAttributes( { searchTriggerLength: value } );
						},
						min: 1,
						max: 6,
						__nextHasNoMarginBottom: true
					} )
				),

				h(
					PanelBody,
					{ title: __( 'Results', 'knowall-child' ), initialOpen: false },
					h( RangeControl, {
						label: __( 'Results per type', 'knowall-child' ),
						value: attributes.resultsPerGroup,
						onChange: function( value ) {
							setAttributes( { resultsPerGroup: value } );
						},
						min: 1,
						max: 20,
						__nextHasNoMarginBottom: true
					} ),
					h( ToggleControl, {
						label: __( 'Group by content type', 'knowall-child' ),
						help: __( 'Adds a heading above each set of results.', 'knowall-child' ),
						checked: attributes.displaygroupheadings,
						onChange: function( value ) {
							setAttributes( { displaygroupheadings: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					h( ToggleControl, {
						label: __( 'Show excerpts', 'knowall-child' ),
						checked: attributes.displayexcerpt,
						onChange: function( value ) {
							setAttributes( { displayexcerpt: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					h( ToggleControl, {
						label: __( 'Include categories and tags', 'knowall-child' ),
						help: __( 'Lists matching taxonomy terms as their own results.', 'knowall-child' ),
						checked: attributes.includeterms,
						onChange: function( value ) {
							setAttributes( { includeterms: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					h(
						'p',
						{ className: 'site-search-editor__note' },
						__( 'Search covers every public post type and taxonomy. Restricted content is filtered per visitor, and the block is hidden from anyone not signed in.', 'knowall-child' )
					)
				)
			);

			/**
			 * A static preview matching render.php: button first, then the filter,
			 * then the input, all inside the .site-search__inputwrapper pill.
			 */
			var wrapperStyle = {};

			if ( attributes.style && attributes.style.color && attributes.style.color.background ) {
				wrapperStyle.backgroundColor = attributes.style.color.background;
			}

			if ( attributes.style && attributes.style.border ) {
				if ( attributes.style.border.radius ) {
					wrapperStyle.borderRadius = attributes.style.border.radius;
				}

				wrapperStyle.border = ( attributes.style.border.width || '1px' ) + ' ' +
					( attributes.style.border.style || 'solid' ) + ' ' +
					( attributes.style.border.color || '#000000' );
			}

			if ( attributes.style && attributes.style.spacing && attributes.style.spacing.padding ) {
				var pad = attributes.style.spacing.padding;

				[ 'top', 'right', 'bottom', 'left' ].forEach( function( side ) {
					if ( pad[ side ] ) {
						wrapperStyle[ 'padding' + side.charAt( 0 ).toUpperCase() + side.slice( 1 ) ] = pad[ side ];
					}
				} );
			}

			// the plugin closes its wrapper style with these two
			wrapperStyle.width = '100%';
			wrapperStyle.boxSizing = 'border-box';

			/**
			 * The button and input inline styles, matching render.php. The
			 * stylesheet alone does not lay these out - the button's flex centring
			 * and 35px width, and the input's flex:1, exist only as inline style
			 * in the plugin, so the preview needs them to match the frontend.
			 */
			var buttonStyle = {
				backgroundColor: attributes.searchiconbgcolor || 'transparent',
				display: 'flex',
				alignItems: 'center',
				justifyContent: 'center',
				border: 'none',
				cursor: 'pointer',
				padding: 0,
				width: '35px'
			};

			var inputStyle = {
				padding: '6px 10px',
				flex: 1,
				border: 'none',
				backgroundColor: 'transparent'
			};

			var preview = h(
				'div',
				{ className: 'heroickb-sb' },
				h(
					'div',
					{ className: 'heroickb-sb-inputwrapper', style: wrapperStyle },
					attributes.displaysearchicon && h(
						'span',
						{
							className: 'heroickb-sb-inputwrapper__btn',
							style: buttonStyle
						},
						h(
							'svg',
							{ className: 'heroickb-site-search__icon', viewBox: '0 0 1792 1792', xmlns: 'http://www.w3.org/2000/svg', focusable: 'false' },
							h( 'path', {
								style: { fill: attributes.searchiconcolor || '#B6B6B6' },
								d: 'M1216 832q0-185-131.5-316.5t-316.5-131.5-316.5 131.5-131.5 316.5 131.5 316.5 316.5 131.5 316.5-131.5 131.5-316.5zm512 832q0 52-38 90t-90 38q-54 0-90-38l-343-342q-179 124-399 124-143 0-273.5-55.5t-225-150-150-225-55.5-273.5 55.5-273.5 150-225 225-150 273.5-55.5 273.5 55.5 225 150 150 225 55.5 273.5q0 220-124 399l343 343q37 37 37 90z'
							} )
						)
					),
					attributes.displaytypefilter && h(
						'div',
						{ className: 'select-container', style: { position: 'relative' } },
						h(
							'select',
							{ className: 'heroickb-sb-inputwrapper__select', disabled: true },
							h( 'option', null, attributes.typeplaceholder || __( 'All types', 'knowall-child' ) ),
							types.map( function( type ) {
								return h( 'option', { key: type.slug }, type.name );
							} )
						)
					),
					h( 'input', {
						type: 'search',
						className: attributes.displaytypefilter ? 'heroickb-sb-inputwrapper__input' : 'heroickb-sb-inputwrapper__input_wo_cat',
						style: inputStyle,
						placeholder: attributes.inputplaceholder || __( 'Search everything...', 'knowall-child' ),
						disabled: true
					} )
				)
			);

			return h( Fragment, null, inspector, h( 'div', blockProps, preview ) );
		},

		// server rendered on the frontend, so nothing is saved to post content
		save: function() {
			return null;
		}
	} );

} )( window.wp );
