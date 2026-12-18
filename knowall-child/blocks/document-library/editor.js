/**
 * Document Library - editor script.
 *
 * Build-free, like the other child theme blocks: elements are created with
 * wp.element.createElement (aliased to h), so no JSX or npm step is involved.
 *
 * The card grid is rendered directly in the editor - not via ServerSideRender -
 * so adding, reordering and retitling files updates instantly. The markup and
 * classes match render.php, so style.css gives the preview the real design.
 */
( function( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var registerBlockType = wp.blocks.registerBlockType;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var MediaUpload = wp.blockEditor.MediaUpload;
	var MediaUploadCheck = wp.blockEditor.MediaUploadCheck;
	var __ = wp.i18n.__;

	var PanelBody = wp.components.PanelBody;
	var Button = wp.components.Button;
	var RangeControl = wp.components.RangeControl;
	var TextControl = wp.components.TextControl;
	var ToggleControl = wp.components.ToggleControl;
	var SelectControl = wp.components.SelectControl;
	var Placeholder = wp.components.Placeholder;

	function h() {
		return el.apply( null, arguments );
	}

	/**
	 * Preview mode per extension. Mirrors
	 * Document_Library_Helpers::get_type_map() - the two must agree, or the
	 * editor would promise a preview the frontend cannot deliver.
	 */
	var TYPE_MAP = {
		jpg: 'image', jpeg: 'image', png: 'image', gif: 'image', webp: 'image',
		avif: 'image', svg: 'image', bmp: 'image', ico: 'image',
		mp4: 'video', m4v: 'video', webm: 'video', ogv: 'video', mov: 'video',
		avi: 'video', mpg: 'video', mpeg: 'video', wmv: 'video', flv: 'video',
		mkv: 'video',
		mp3: 'audio', wav: 'audio', ogg: 'audio', m4a: 'audio',
		pdf: 'frame', txt: 'frame', csv: 'frame', html: 'frame', htm: 'frame',
		doc: 'office', docx: 'office', xls: 'office', xlsx: 'office',
		ppt: 'office', pptx: 'office', odt: 'office', ods: 'office', odp: 'office',
		zip: 'file', rar: 'file', '7z': 'file'
	};

	var TYPE_LABELS = {
		pdf: 'PDF', doc: 'Document', docx: 'Document', xls: 'Spreadsheet',
		xlsx: 'Spreadsheet', ppt: 'Presentation', pptx: 'Presentation',
		txt: 'Text', csv: 'Spreadsheet', zip: 'Archive'
	};

	// icon paths, matching Document_Library_Helpers::get_icon()
	var ICON_PATHS = {
		video: 'M8 5v14l11-7z',
		audio: 'M3 9v6h4l5 5V4L7 9H3zm13.5 3a4.5 4.5 0 0 0-2.5-4v8a4.5 4.5 0 0 0 2.5-4z',
		image: 'M21 19V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2zM8.5 13.5l2 2.5 3.5-4.5 4.5 6H5l3.5-4z',
		frame: 'M3 3h8v8H3V3zm10 0h8v8h-8V3zM3 13h8v8H3v-8zm10 0h8v8h-8v-8z',
		office: 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm0 2.5L18.5 9H14V4.5zM8 13h8v1.5H8V13zm0 3.5h8V18H8v-1.5z',
		file: 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm0 2.5L18.5 9H14V4.5zM8 13h8v1.5H8V13zm0 3.5h8V18H8v-1.5z'
	};

	function extOf( url ) {
		if ( ! url ) {
			return '';
		}
		var clean = String( url ).split( '?' )[ 0 ].split( '#' )[ 0 ];
		var parts = clean.split( '.' );
		return parts.length > 1 ? parts.pop().toLowerCase() : '';
	}

	function modeOf( ext ) {
		return TYPE_MAP[ ext ] || 'file';
	}

	function labelOf( ext ) {
		if ( TYPE_LABELS[ ext ] ) {
			return TYPE_LABELS[ ext ];
		}
		var mode = modeOf( ext );
		if ( mode === 'image' ) { return __( 'Image', 'knowall-child' ); }
		if ( mode === 'video' ) { return __( 'Video', 'knowall-child' ); }
		if ( mode === 'audio' ) { return __( 'Audio', 'knowall-child' ); }
		return ext.toUpperCase();
	}

	function Icon( props ) {
		return h(
			'span',
			{ className: 'document-library__icon', 'aria-hidden': 'true' },
			h(
				'svg',
				{
					className: 'document-library__icon-svg',
					xmlns: 'http://www.w3.org/2000/svg',
					viewBox: '0 0 24 24',
					focusable: 'false'
				},
				h( 'path', { d: ICON_PATHS[ props.mode ] || ICON_PATHS.file } )
			)
		);
	}

	/**
	 * Turn a media library selection into the stored item shape.
	 * Only the id, url and titles are kept - extension and preview mode are
	 * re-derived at render time, so a replaced file stays correct.
	 */
	function toItem( media ) {
		return {
			id: media.id || 0,
			url: media.url || '',
			title: media.title || media.filename || '',
			subtitle: ''
		};
	}

	registerBlockType( 'knowall-child/document-library', {
		edit: function( props ) {
			var attributes = props.attributes;
			var setAttributes = props.setAttributes;
			var clientId = props.clientId;

			var blockProps = useBlockProps( {
				className: 'document-library document-library--cols-' + ( attributes.columns || 2 ) +
					( attributes.showIcons ? ' document-library--has-icons' : '' )
			} );

			if ( ! attributes.blockId && clientId ) {
				setAttributes( { blockId: 'document-library-' + clientId.slice( 0, 8 ) } );
			}

			var items = attributes.items || [];

			function setItems( next ) {
				setAttributes( { items: next } );
			}

			function onSelect( media ) {
				var list = Array.isArray( media ) ? media : [ media ];

				// keep existing entries and append what is new, so re-opening
				// the library does not discard per-item titles already edited
				var existing = {};
				items.forEach( function( item ) {
					if ( item.id ) {
						existing[ item.id ] = true;
					}
				} );

				var added = list
					.filter( function( m ) {
						return m && m.url && ! existing[ m.id ];
					} )
					.map( toItem );

				if ( added.length ) {
					setItems( items.concat( added ) );
				}
			}

			function updateItem( index, changes ) {
				setItems( items.map( function( item, i ) {
					return i === index ? Object.assign( {}, item, changes ) : item;
				} ) );
			}

			function removeItem( index ) {
				setItems( items.filter( function( item, i ) {
					return i !== index;
				} ) );
			}

			function moveItem( index, delta ) {
				var target = index + delta;
				if ( target < 0 || target >= items.length ) {
					return;
				}
				var next = items.slice();
				var moved = next.splice( index, 1 )[ 0 ];
				next.splice( target, 0, moved );
				setItems( next );
			}

			var addButton = h( MediaUploadCheck, null,
				h( MediaUpload, {
					multiple: true,
					gallery: false,
					addToGallery: false,
					// no `allowedTypes`: the block accepts documents, images,
					// video and archives, and restricting by MIME here would
					// hide valid uploads such as .doc from the picker
					onSelect: onSelect,
					render: function( open ) {
						return h( Button, {
							variant: 'primary',
							onClick: open.open
						}, items.length
							? __( 'Add more files', 'knowall-child' )
							: __( 'Upload files', 'knowall-child' ) );
					}
				} )
			);

			var inspector = h(
				InspectorControls,
				null,
				h(
					PanelBody,
					{ title: __( 'Layout', 'knowall-child' ), initialOpen: true },
					h( TextControl, {
						label: __( 'Heading', 'knowall-child' ),
						help: __( 'Leave blank to hide the heading.', 'knowall-child' ),
						value: attributes.heading,
						onChange: function( value ) {
							setAttributes( { heading: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					h( RangeControl, {
						label: __( 'Columns', 'knowall-child' ),
						help: __( 'Reduces automatically on tablet and mobile.', 'knowall-child' ),
						value: attributes.columns,
						onChange: function( value ) {
							setAttributes( { columns: value } );
						},
						min: 1,
						max: 4,
						__nextHasNoMarginBottom: true
					} ),
					h( ToggleControl, {
						label: __( 'Show file icons', 'knowall-child' ),
						checked: attributes.showIcons,
						onChange: function( value ) {
							setAttributes( { showIcons: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					h( ToggleControl, {
						label: __( 'Show descriptions', 'knowall-child' ),
						help: __( 'Displays the optional description under each title.', 'knowall-child' ),
						checked: attributes.showSubtitles,
						onChange: function( value ) {
							setAttributes( { showSubtitles: value } );
						},
						__nextHasNoMarginBottom: true
					} )
				),

				h(
					PanelBody,
					{ title: __( 'Opening files', 'knowall-child' ), initialOpen: false },
					h( SelectControl, {
						label: __( 'Open files in', 'knowall-child' ),
						value: attributes.openIn,
						options: [
							{ value: 'popup', label: __( 'Popup viewer', 'knowall-child' ) },
							{ value: 'tab', label: __( 'New browser tab', 'knowall-child' ) }
						],
						onChange: function( value ) {
							setAttributes( { openIn: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					h(
						'p',
						{ className: 'document-library-editor__note' },
						__( 'PDF, text, image, audio and video files preview directly in the popup. Word, Excel and PowerPoint files are rendered through the Microsoft Office viewer, which requires the site to be publicly reachable.', 'knowall-child' )
					)
				),

				h(
					PanelBody,
					{ title: __( 'Files', 'knowall-child' ), initialOpen: true },
					! items.length && h(
						'p',
						{ className: 'document-library-editor__note' },
						__( 'No files added yet.', 'knowall-child' )
					),
					items.map( function( item, index ) {
						var ext = extOf( item.url );

						return h(
							'div',
							{ key: item.id || index, className: 'document-library-editor__row' },
							h(
								'div',
								{ className: 'document-library-editor__row-head' },
								h(
									'strong',
									{ className: 'document-library-editor__row-name' },
									item.title || __( '(untitled)', 'knowall-child' )
								),
								h(
									'span',
									{ className: 'document-library-editor__row-type' },
									labelOf( ext )
								)
							),
							h( TextControl, {
								label: __( 'Title', 'knowall-child' ),
								value: item.title || '',
								onChange: function( value ) {
									updateItem( index, { title: value } );
								},
								__nextHasNoMarginBottom: true
							} ),
							h( TextControl, {
								label: __( 'Description', 'knowall-child' ),
								value: item.subtitle || '',
								onChange: function( value ) {
									updateItem( index, { subtitle: value } );
								},
								__nextHasNoMarginBottom: true
							} ),
							h(
								'div',
								{ className: 'document-library-editor__row-actions' },
								h( Button, {
									icon: 'arrow-up-alt2',
									label: __( 'Move up', 'knowall-child' ),
									size: 'small',
									disabled: index === 0,
									onClick: function() {
										moveItem( index, -1 );
									}
								} ),
								h( Button, {
									icon: 'arrow-down-alt2',
									label: __( 'Move down', 'knowall-child' ),
									size: 'small',
									disabled: index === items.length - 1,
									onClick: function() {
										moveItem( index, 1 );
									}
								} ),
								h( Button, {
									isDestructive: true,
									variant: 'tertiary',
									size: 'small',
									onClick: function() {
										removeItem( index );
									}
								}, __( 'Remove', 'knowall-child' ) )
							)
						);
					} )
				)
			);

			// empty state: the upload button is the whole block
			if ( ! items.length ) {
				return h(
					Fragment,
					null,
					inspector,
					h(
						'div',
						blockProps,
						h(
							Placeholder,
							{
								icon: 'media-document',
								label: __( 'Document Library', 'knowall-child' ),
								instructions: __( 'Upload PDFs, documents, images or videos. They appear as cards that open in a popup.', 'knowall-child' )
							},
							addButton
						)
					)
				);
			}

			return h(
				Fragment,
				null,
				inspector,
				h(
					'div',
					blockProps,
					attributes.heading && attributes.heading.trim()
						? h( 'h2', { className: 'document-library__heading' }, attributes.heading )
						: null,
					h(
						'ul',
						{ className: 'document-library__list', role: 'list' },
						items.map( function( item, index ) {
							var ext = extOf( item.url );
							var mode = modeOf( ext );

							return h(
								'li',
								{ key: item.id || index, className: 'document-library__item' },
								h(
									'span',
									{ className: 'document-library__card document-library__card--' + mode },
									attributes.showIcons && h( Icon, { mode: mode } ),
									h(
										'span',
										{ className: 'document-library__text' },
										h(
											'span',
											{ className: 'document-library__title' },
											item.title || __( '(untitled)', 'knowall-child' )
										),
										attributes.showSubtitles && item.subtitle
											? h( 'span', { className: 'document-library__subtitle' }, item.subtitle )
											: null
									),
									h(
										'span',
										{ className: 'document-library__open', 'aria-hidden': 'true' },
										h(
											'svg',
											{ xmlns: 'http://www.w3.org/2000/svg', viewBox: '0 0 24 24', focusable: 'false' },
											h( 'path', {
												d: 'M14 3h7v7h-2V6.4l-8.3 8.3-1.4-1.4L17.6 5H14V3zM5 5h5v2H6v11h11v-4h2v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1z'
											} )
										)
									)
								)
							);
						} )
					),
					h( 'div', { className: 'document-library-editor__add' }, addButton )
				)
			);
		},

		// server rendered on the frontend, so nothing is saved to post content
		save: function() {
			return null;
		}
	} );

} )( window.wp );
