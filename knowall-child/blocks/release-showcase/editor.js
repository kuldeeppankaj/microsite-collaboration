/**
 * Releases Showcase - editor script.
 *
 * Build-free, like the other release blocks: elements are created with
 * wp.element.createElement (aliased to h), so no JSX or npm step is involved.
 *
 * The preview queries real releases through the core data store, mirroring the
 * reference block. That means no ServerSideRender: the list shows actual titles
 * while editing, and "Related" falls back to latest in the editor because there
 * is no current release to relate to inside a template.
 */
( function( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var registerBlockType = wp.blocks.registerBlockType;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useSelect = wp.data.useSelect;
	var decodeEntities = wp.htmlEntities.decodeEntities;
	var __ = wp.i18n.__;

	var PanelBody = wp.components.PanelBody;
	var RangeControl = wp.components.RangeControl;
	var SelectControl = wp.components.SelectControl;
	var ToggleControl = wp.components.ToggleControl;
	var Spinner = wp.components.Spinner;

	function h() {
		return el.apply( null, arguments );
	}

	/**
	 * The document glyph render.php inlines, so the editor list matches the
	 * frontend exactly.
	 */
	function ReleaseIcon() {
		return h(
			'span',
			{ className: 'release-showcase-list__entry-icon' },
			h(
				'svg',
				{
					xmlns: 'http://www.w3.org/2000/svg',
					viewBox: '0 0 384 512',
					className: 'release-showcase-icon',
					'aria-hidden': 'true',
					focusable: 'false'
				},
				h( 'path', {
					d: 'M288 248v28c0 6.6-5.4 12-12 12H108c-6.6 0-12-5.4-12-12v-28c0-6.6 5.4-12 12-12h168c6.6 0 12 5.4 12 12zm-12 72H108c-6.6 0-12 5.4-12 12v28c0 6.6 5.4 12 12 12h168c6.6 0 12-5.4 12-12v-28c0-6.6-5.4-12-12-12zm108-188.1V464c0 26.5-21.5 48-48 48H48c-26.5 0-48-21.5-48-48V48C0 21.5 21.5 0 48 0h204.1C264.8 0 277 5.1 286 14.1L369.9 98c9 8.9 14.1 21.2 14.1 33.9zm-128-80V128h76.1L256 51.9zM336 464V176H232c-13.3 0-24-10.7-24-24V48H48v416h288z'
				} )
			)
		);
	}

	registerBlockType( 'knowall-child/release-showcase', {
		edit: function( props ) {
			var attributes = props.attributes;
			var setAttributes = props.setAttributes;

			var blockProps = useBlockProps();

			var count = attributes.postsToShow || 5;

			// Real releases for the preview. "Related" has no current release to
			// relate to while editing a template, so the preview falls back to
			// latest - the frontend still filters by category.
			var releases = useSelect( function( select ) {
				var query = {
					per_page: count,
					status: 'publish',
					_fields: 'id,title,link'
				};

				if ( 'title' === attributes.releaseType ) {
					query.orderby = 'title';
					query.order = 'asc';
				} else {
					query.orderby = 'date';
					query.order = 'desc';
				}

				return select( 'core' ).getEntityRecords( 'postType', 'release', query );
			}, [ count, attributes.releaseType ] );

			var inspector = h(
				InspectorControls,
				null,
				h(
					PanelBody,
					{ title: __( 'Settings', 'knowall-child' ), initialOpen: true },
					h( SelectControl, {
						label: __( 'Release Type', 'knowall-child' ),
						value: attributes.releaseType,
						options: [
							{ value: 'related', label: __( 'Related Releases', 'knowall-child' ) },
							{ value: 'date', label: __( 'Latest', 'knowall-child' ) },
							{ value: 'title', label: __( 'Title A-Z', 'knowall-child' ) }
						],
						help: 'related' === attributes.releaseType
							? __( 'Releases sharing a category with the current release.', 'knowall-child' )
							: '',
						onChange: function( value ) {
							setAttributes( { releaseType: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					h( RangeControl, {
						label: __( 'No. of releases to display', 'knowall-child' ),
						value: count,
						onChange: function( value ) {
							setAttributes( { postsToShow: value } );
						},
						min: 1,
						max: 20,
						__nextHasNoMarginBottom: true
					} ),
					h( ToggleControl, {
						label: __( 'Show Icon', 'knowall-child' ),
						checked: attributes.showReleaseIcon,
						onChange: function( value ) {
							setAttributes( { showReleaseIcon: value } );
						},
						__nextHasNoMarginBottom: true
					} )
				)
			);

			var body;

			if ( releases === null ) {
				body = h( Spinner, null );
			} else if ( ! releases.length ) {
				body = h(
					'p',
					{ className: 'release-showcase__empty' },
					__( 'No releases found.', 'knowall-child' )
				);
			} else {
				body = h(
					'ul',
					{ className: 'release-showcase-list' },
					releases.map( function( release ) {
						return h(
							'li',
							{ key: release.id, className: 'release-showcase-list__item' },
							h(
								'a',
								{
									href: release.link,
									className: 'release-showcase-link',
									// the preview is illustrative; clicks select the block
									onClick: function( event ) {
										event.preventDefault();
									}
								},
								attributes.showReleaseIcon && h( ReleaseIcon, null ),
								h(
									'span',
									{ className: 'release-showcase-list__entry-title' },
									release.title && release.title.rendered
										? decodeEntities( release.title.rendered )
										: __( '(no title)', 'knowall-child' )
								)
							)
						);
					} )
				);
			}

			return h(
				Fragment,
				null,
				inspector,
				h(
					'div',
					blockProps,
					h( 'div', { className: 'release-showcase' }, body )
				)
			);
		},

		// server rendered on the frontend, so nothing is saved to post content
		save: function() {
			return null;
		}
	} );

} )( window.wp );
