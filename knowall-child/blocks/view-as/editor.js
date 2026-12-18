/**
 * Viewing As Switcher - editor script.
 *
 * Build-free, like the other child theme blocks: elements are created with
 * wp.element.createElement (aliased to h), so no JSX or npm step is involved.
 *
 * The editor draws a representative preview rather than server rendering,
 * because the real control depends on who is logged in and what role they hold -
 * inside the Site Editor that is the administrator, so a server render would
 * always show all five roles regardless of who eventually sees the page.
 */
( function( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var registerBlockType = wp.blocks.registerBlockType;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var PanelBody = wp.components.PanelBody;
	var __ = wp.i18n.__;

	function h() {
		return el.apply( null, arguments );
	}

	registerBlockType( 'knowall-child/view-as', {
		edit: function() {
			var blockProps = useBlockProps();

			// the sample roles, matching the short labels the frontend uses
			var sample = [ 'Agent', 'Sup', 'Mgr', 'Dir', 'Admin' ];

			return h(
				Fragment,
				null,
				h(
					InspectorControls,
					null,
					h(
						PanelBody,
						{ title: __( 'About this block', 'knowall-child' ), initialOpen: true },
						h(
							'p',
							{ style: { fontSize: '12px', color: '#757575', margin: 0 } },
							__( 'Each visitor only sees their own role and the roles below it. An Agent sees no switcher at all, and logged out visitors see nothing.', 'knowall-child' )
						)
					)
				),
				h(
					'div',
					blockProps,
					h(
						'div',
						{ className: 'company-view-as' },
						h( 'span', { className: 'company-view-as__label' }, __( 'Viewing as', 'knowall-child' ) ),
						h(
							'div',
							{ className: 'company-view-as__options' },
							sample.map( function( label, index ) {
								return h(
									'span',
									{
										key: label,
										// the first pill shows the active state
										className: 'company-view-as__option' + ( index === 0 ? ' is-current' : '' )
									},
									label
								);
							} )
						)
					)
				)
			);
		},

		// server rendered on the frontend, so nothing is saved to post content
		save: function() {
			return null;
		}
	} );

} )( window.wp );
