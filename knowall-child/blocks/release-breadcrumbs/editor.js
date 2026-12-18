/**
 * Release Breadcrumbs - editor script.
 *
 * Build-free, like the release card block: elements are created with
 * wp.element.createElement (aliased to h), so no JSX or npm step is involved.
 *
 * Unlike the card block this does NOT use ServerSideRender. The real trail
 * depends on the release or category being viewed, which does not exist while
 * editing a template, so a server render would come back empty. Instead the
 * editor draws a representative sample trail using the same markup and classes
 * as render.php, so the preview still carries the real styling.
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
	var ToggleControl = wp.components.ToggleControl;
	var TextControl = wp.components.TextControl;
	var SelectControl = wp.components.SelectControl;
	var ComboboxControl = wp.components.ComboboxControl;
	var Notice = wp.components.Notice;

	function h() {
		return el.apply( null, arguments );
	}


	/**
	 * Searchable page picker for the archive crumb. Uses a combobox rather than
	 * a plain select so sites with many pages stay usable.
	 */
	function PagePicker( props ) {
		var value = props.value;
		var onChange = props.onChange;

		var pages = useSelect( function( select ) {
			return select( 'core' ).getEntityRecords( 'postType', 'page', {
				per_page: -1,
				status: 'publish',
				orderby: 'title',
				order: 'asc',
				_fields: 'id,title'
			} );
		}, [] );

		var options = [ { value: 0, label: __( '— Releases archive —', 'knowall-child' ) } ];

		if ( pages ) {
			pages.forEach( function( page ) {
				options.push( {
					value: page.id,
					// rendered titles can contain entities; strip tags for the list
					label: page.title && page.title.rendered
						? page.title.rendered.replace( /<[^>]*>/g, '' )
						: __( '(no title)', 'knowall-child' )
				} );
			} );
		}

		return h( ComboboxControl, {
			label: __( 'Link to page', 'knowall-child' ),
			help: __( 'Choose the page this crumb links to. Leave as the archive to use the Releases archive.', 'knowall-child' ),
			value: value || 0,
			options: options,
			onChange: function( next ) {
				// clearing the combobox yields null - treat that as the archive
				onChange( next ? parseInt( next, 10 ) : 0 );
			},
			__nextHasNoMarginBottom: true
		} );
	}

	registerBlockType( 'knowall-child/release-breadcrumbs', {
		edit: function( props ) {
			var attributes = props.attributes;
			var setAttributes = props.setAttributes;
			var clientId = props.clientId;

			var blockProps = useBlockProps();

			if ( ! attributes.blockId && clientId ) {
				setAttributes( { blockId: 'release-breadcrumb-' + clientId.slice( 0, 8 ) } );
			}

			// title of the chosen page, so the preview shows the real label
			var archiveLabel = useSelect( function( select ) {
				if ( ! attributes.archivePageId ) {
					return '';
				}

				var page = select( 'core' ).getEntityRecord( 'postType', 'page', attributes.archivePageId );

				return page && page.title && page.title.rendered
					? page.title.rendered.replace( /<[^>]*>/g, '' )
					: '';
			}, [ attributes.archivePageId ] );

			var inspector = h(
				InspectorControls,
				null,
				h(
					PanelBody,
					{ title: __( 'Breadcrumb Links', 'knowall-child' ), initialOpen: true },
					h( ToggleControl, {
						label: __( 'Show Home Link', 'knowall-child' ),
						help: __( 'Start the trail with a link to the site home page.', 'knowall-child' ),
						checked: attributes.showHomeLink,
						onChange: function( value ) {
							setAttributes( { showHomeLink: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					h( SelectControl, {
						label: __( 'Section', 'knowall-child' ),
						value: attributes.taxonomy || 'release_category',
						options: [
							{ value: 'release_category', label: __( 'Releases', 'knowall-child' ) },
							{ value: 'workflow_category', label: __( 'Common Workflows', 'knowall-child' ) }
						],
						onChange: function( value ) {
							setAttributes( { taxonomy: value } );
						},
						help: __( 'Which section this breadcrumb describes. The trail only renders on pages belonging to it.', 'knowall-child' ),
						__nextHasNoMarginBottom: true
					} ),
					attributes.showHomeLink && h( TextControl, {
						label: __( 'Home Label', 'knowall-child' ),
						value: attributes.homeText,
						placeholder: __( 'Home', 'knowall-child' ),
						onChange: function( value ) {
							setAttributes( { homeText: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					h( ToggleControl, {
						label: __( 'Show Section Link', 'knowall-child' ),
						help: __( 'The second crumb, between Home and the categories.', 'knowall-child' ),
						checked: attributes.showArchiveLink,
						onChange: function( value ) {
							setAttributes( { showArchiveLink: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					attributes.showArchiveLink && h(
						Fragment,
						null,
						h( PagePicker, {
							value: attributes.archivePageId,
							onChange: function( value ) {
								setAttributes( { archivePageId: value } );
							}
						} ),
						h( TextControl, {
							label: __( 'Label Override', 'knowall-child' ),
							help: attributes.archivePageId
								? __( 'Leave blank to use the page title.', 'knowall-child' )
								: __( 'Leave blank to use the post type name.', 'knowall-child' ),
							value: attributes.archiveText,
							placeholder: __( 'Releases', 'knowall-child' ),
							onChange: function( value ) {
								setAttributes( { archiveText: value } );
							},
							__nextHasNoMarginBottom: true
						} )
					),
					h( ToggleControl, {
						label: __( 'Show Current Page', 'knowall-child' ),
						help: __( 'End the trail with the current release or category.', 'knowall-child' ),
						checked: attributes.showCurrentItem,
						onChange: function( value ) {
							setAttributes( { showCurrentItem: value } );
						},
						__nextHasNoMarginBottom: true
					} )
				),

				! attributes.showHomeLink && ! attributes.showArchiveLink && ! attributes.showCurrentItem && h(
					PanelBody,
					{ title: __( 'Notice', 'knowall-child' ), initialOpen: true },
					h(
						Notice,
						{ status: 'warning', isDismissible: false },
						__( 'Every part of the trail is hidden, so only category levels will show.', 'knowall-child' )
					)
				)
			);

			/**
			 * A representative sample trail, rather than a server render.
			 *
			 * The real trail depends on the release or category being viewed,
			 * which does not exist while editing a template - a server render
			 * would come back empty and show a placeholder instead of a design.
			 * The markup and classes match render.php, so the editor preview
			 * carries the real styling.
			 */
			var sampleCrumbs = [];

			if ( attributes.showHomeLink ) {
				sampleCrumbs.push( attributes.homeText || __( 'Home', 'knowall-child' ) );
			}

			if ( attributes.showArchiveLink ) {
				sampleCrumbs.push( attributes.archiveText || archiveLabel || __( 'Releases', 'knowall-child' ) );
			}

			sampleCrumbs.push( __( 'Parent Category', 'knowall-child' ) );
			sampleCrumbs.push( __( 'Sub Category', 'knowall-child' ) );

			if ( attributes.showCurrentItem ) {
				sampleCrumbs.push( __( 'Current Article Title', 'knowall-child' ) );
			}

			// the font size class core would serialize onto the wrapper
			var fontClass = attributes.fontSize
				? 'has-' + attributes.fontSize + '-font-size'
				: '';

			/**
			 * Markup mirrors the reference block's editor preview exactly:
			 * section (block props) > div#id > div.release-breadcrumb-wrap >
			 * ol.release-breadcrumb > li > a. Every crumb is an anchor including
			 * the last, so the trail reads as one uniform colour.
			 */
			return h(
				Fragment,
				null,
				inspector,
				h(
					'section',
					blockProps,
					h(
						'div',
						{ id: attributes.blockId || undefined },
						h(
							'div',
							{ className: ( 'release-breadcrumb-wrap ' + fontClass ).trim() },
							h(
								'ol',
								{ className: 'release-breadcrumb' },
								sampleCrumbs.map( function( label, index ) {
									return h(
										'li',
										{ key: index },
										h( 'a', { href: '#' }, label )
									);
								} )
							)
						)
					)
				)
			);
		},

		// server rendered on the frontend too, so nothing is saved to post content
		save: function() {
			return null;
		}
	} );

} )( window.wp );
