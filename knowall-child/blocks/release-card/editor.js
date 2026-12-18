/**
 * Release Category Card - editor script.
 *
 * Deliberately build-free: no JSX, no webpack, no npm. Elements are created
 * with wp.element.createElement (aliased to h below), so this file can be
 * edited and reloaded directly in the child theme.
 *
 * The canvas preview is server rendered via ServerSideRender, so the editor and
 * the frontend share the single markup source in class-release-card-renderer.php
 * and can never drift apart.
 */
( function( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useState = wp.element.useState;
	var registerBlockType = wp.blocks.registerBlockType;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var BlockControls = wp.blockEditor.BlockControls;
	var HeadingLevelDropdown = wp.blockEditor.HeadingLevelDropdown;
	var ServerSideRender = wp.serverSideRender;
	var useSelect = wp.data.useSelect;
	var __ = wp.i18n.__;

	var PanelBody = wp.components.PanelBody;
	var PanelRow = wp.components.PanelRow;
	var ToggleControl = wp.components.ToggleControl;
	var RangeControl = wp.components.RangeControl;
	var SelectControl = wp.components.SelectControl;
	var CheckboxControl = wp.components.CheckboxControl;
	var Button = wp.components.Button;
	var Spinner = wp.components.Spinner;
	var Notice = wp.components.Notice;

	/**
	 * The section taxonomies this block can list.
	 *
	 * The block is used for both Releases and Common Workflows - the layout and
	 * every option are identical, only the vocabulary differs - so one block serves
	 * both rather than maintaining two near-copies.
	 */
	var SECTIONS = [
		{ value: 'release_category', label: 'Releases' },
		{ value: 'workflow_category', label: 'Common Workflows' }
	];

	var DEFAULT_TAXONOMY = 'release_category';

	/**
	 * Short alias so nested createElement trees stay readable without JSX.
	 */
	function h() {
		return el.apply( null, arguments );
	}

	/**
	 * Reconcile the saved slim entries against the categories that actually
	 * exist right now.
	 *
	 * Saved order wins for known ids; categories created since the last save are
	 * appended (enabled) so they show up without needing a resave, and entries
	 * whose term has been deleted are dropped.
	 *
	 * @param {Array} saved Saved [{id, enabled}] entries.
	 * @param {Array} terms Terms currently returned by the REST API.
	 * @return {Array} Reconciled [{id, enabled}] entries.
	 */
	function reconcileEntries( saved, terms ) {
		var termIds = terms.map( function( term ) {
			return term.id;
		} );

		var seen = {};
		var reconciled = [];

		( saved || [] ).forEach( function( entry ) {
			if ( ! entry || typeof entry.id === 'undefined' ) {
				return;
			}

			var id = parseInt( entry.id, 10 );

			if ( termIds.indexOf( id ) === -1 || seen[ id ] ) {
				return;
			}

			seen[ id ] = true;
			reconciled.push( {
				id: id,
				enabled: entry.enabled !== false
			} );
		} );

		termIds.forEach( function( id ) {
			if ( ! seen[ id ] ) {
				reconciled.push( { id: id, enabled: true } );
			}
		} );

		return reconciled;
	}

	/**
	 * The category picker: enable/disable and reorder the cards.
	 */
	function CategoryPicker( props ) {
		var attributes = props.attributes;
		var setAttributes = props.setAttributes;

		//blocks saved before the attribute existed listed releases
		var taxonomy = attributes.taxonomy || DEFAULT_TAXONOMY;

		var terms = useSelect( function( select ) {
			var store = select( 'core' );

			return {
				records: store.getEntityRecords( 'taxonomy', taxonomy, {
					per_page: -1,
					orderby: 'name',
					order: 'asc',
					_fields: 'id,name,parent'
				} ),
				isResolving: store.isResolving( 'getEntityRecords', [
					'taxonomy',
					taxonomy,
					{
						per_page: -1,
						orderby: 'name',
						order: 'asc',
						_fields: 'id,name,parent'
					}
				] )
			};
		}, [ taxonomy ] );

		if ( terms.isResolving || terms.records === null ) {
			return h( PanelRow, null, h( Spinner, null ) );
		}

		if ( ! terms.records.length ) {
			return h(
				Notice,
				{ status: 'info', isDismissible: false },
				__( 'No release categories found. Create one under Releases → Categories.', 'knowall-child' )
			);
		}

		var entries = reconcileEntries( attributes.categories, terms.records );

		// Name lookup so the list can render saved order without another query.
		var namesById = {};
		terms.records.forEach( function( term ) {
			namesById[ term.id ] = term.name;
		} );

		function update( next ) {
			setAttributes( { categories: next } );
		}

		function toggle( index ) {
			var next = entries.map( function( entry, i ) {
				if ( i !== index ) {
					return entry;
				}
				return { id: entry.id, enabled: ! entry.enabled };
			} );
			update( next );
		}

		function move( index, delta ) {
			var target = index + delta;

			if ( target < 0 || target >= entries.length ) {
				return;
			}

			var next = entries.slice();
			var moved = next.splice( index, 1 )[ 0 ];
			next.splice( target, 0, moved );
			update( next );
		}

		return h(
			'ul',
			{ className: 'release-card-picker' },
			entries.map( function( entry, index ) {
				return h(
					'li',
					{ key: entry.id, className: 'release-card-picker__row' },
					h( CheckboxControl, {
						label: namesById[ entry.id ] || __( '(untitled)', 'knowall-child' ),
						checked: entry.enabled,
						onChange: function() {
							toggle( index );
						},
						__nextHasNoMarginBottom: true
					} ),
					h(
						'span',
						{ className: 'release-card-picker__actions' },
						h( Button, {
							icon: 'arrow-up-alt2',
							label: __( 'Move up', 'knowall-child' ),
							size: 'small',
							disabled: index === 0,
							onClick: function() {
								move( index, -1 );
							}
						} ),
						h( Button, {
							icon: 'arrow-down-alt2',
							label: __( 'Move down', 'knowall-child' ),
							size: 'small',
							disabled: index === entries.length - 1,
							onClick: function() {
								move( index, 1 );
							}
						} )
					)
				);
			} )
		);
	}

	/**
	 * Placeholder shown when the server render comes back empty, so an
	 * all-disabled block is not an invisible dead zone on the canvas.
	 */
	function EmptyPreview() {
		return h(
			'div',
			{ className: 'release-card-empty' },
			h( 'p', null, __( 'No release categories to display.', 'knowall-child' ) ),
			h(
				'p',
				{ className: 'release-card-empty__hint' },
				__( 'Enable at least one category in the block sidebar, or create one under Releases → Categories.', 'knowall-child' )
			)
		);
	}

	registerBlockType( 'knowall-child/release-card', {
		edit: function( props ) {
			var attributes = props.attributes;
			var setAttributes = props.setAttributes;
			var clientId = props.clientId;

			var blockProps = useBlockProps();

			// blockId scopes the wrapper id; derived from clientId so it is stable
			// across reloads and unique per inserted block.
			if ( ! attributes.blockId && clientId ) {
				setAttributes( { blockId: 'release-card-' + clientId.slice( 0, 8 ) } );
			}

			var inspector = h(
				InspectorControls,
				null,
				h(
					PanelBody,
					{ title: __( 'Section', 'knowall-child' ), initialOpen: true },
					h( SelectControl, {
						label: __( 'Show categories from', 'knowall-child' ),
						value: attributes.taxonomy || DEFAULT_TAXONOMY,
						options: SECTIONS,
						onChange: function( value ) {
							/**
							 * Clearing the selection is deliberate: the saved entries are
							 * term IDs from the previous vocabulary, and keeping them
							 * would render cards for terms that do not exist in the new
							 * one.
							 */
							setAttributes( { taxonomy: value, categories: [] } );
						},
						help: __( 'Which set of categories this block lists. Changing this clears the current selection.', 'knowall-child' ),
						__nextHasNoMarginBottom: true
					} )
				),
				h(
					PanelBody,
					{ title: __( 'Layout', 'knowall-child' ), initialOpen: true },
					h( RangeControl, {
						label: __( 'Columns', 'knowall-child' ),
						value: attributes.categoryColumns,
						onChange: function( value ) {
							setAttributes( { categoryColumns: value } );
						},
						min: 1,
						max: 4,
						__nextHasNoMarginBottom: true
					} ),
					h( SelectControl, {
						label: __( 'Card style', 'knowall-child' ),
						value: attributes.cardType,
						options: [
							{ label: __( 'Simple', 'knowall-child' ), value: 'simple' },
							{ label: __( 'Top icon', 'knowall-child' ), value: 'top-icon' },
							{ label: __( 'Left icon', 'knowall-child' ), value: 'left-icon' }
						],
						onChange: function( value ) {
							setAttributes( { cardType: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					h( SelectControl, {
						label: __( 'Text alignment', 'knowall-child' ),
						value: attributes.categoryAlign,
						options: [
							{ label: __( 'Left', 'knowall-child' ), value: 'left' },
							{ label: __( 'Center', 'knowall-child' ), value: 'center' },
							{ label: __( 'Right', 'knowall-child' ), value: 'right' }
						],
						onChange: function( value ) {
							setAttributes( { categoryAlign: value } );
						},
						__nextHasNoMarginBottom: true
					} )
				),

				h(
					PanelBody,
					{ title: __( 'Content', 'knowall-child' ), initialOpen: true },
					h( ToggleControl, {
						label: __( 'Show category icon', 'knowall-child' ),
						checked: attributes.showCategoryIcon,
						onChange: function( value ) {
							setAttributes( { showCategoryIcon: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					attributes.showCategoryIcon && h( SelectControl, {
						label: __( 'Icon alignment', 'knowall-child' ),
						value: attributes.categoryIconPosition,
						options: [
							{ label: __( 'Start', 'knowall-child' ), value: 'flex-start' },
							{ label: __( 'Center', 'knowall-child' ), value: 'center' },
							{ label: __( 'End', 'knowall-child' ), value: 'flex-end' }
						],
						onChange: function( value ) {
							setAttributes( { categoryIconPosition: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					h( ToggleControl, {
						label: __( 'Show category name', 'knowall-child' ),
						checked: attributes.showCategoryName,
						onChange: function( value ) {
							setAttributes( { showCategoryName: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					h( ToggleControl, {
						label: __( 'Show description', 'knowall-child' ),
						checked: attributes.showCategoryDescription,
						onChange: function( value ) {
							setAttributes( { showCategoryDescription: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					h( ToggleControl, {
						label: __( 'Show release count', 'knowall-child' ),
						checked: attributes.showCategoryPostsCount,
						onChange: function( value ) {
							setAttributes( { showCategoryPostsCount: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					attributes.showCategoryPostsCount && h( SelectControl, {
						label: __( 'Count position', 'knowall-child' ),
						value: attributes.postsCountPosition,
						options: [
							{ label: __( 'Beside title', 'knowall-child' ), value: 'beside-title' },
							{ label: __( 'After title', 'knowall-child' ), value: 'after-title' },
							{ label: __( 'Below description', 'knowall-child' ), value: 'below-description' }
						],
						onChange: function( value ) {
							setAttributes( { postsCountPosition: value } );
						},
						__nextHasNoMarginBottom: true
					} )
				),

				h(
					PanelBody,
					{ title: __( 'Release List', 'knowall-child' ), initialOpen: false },
					h( ToggleControl, {
						label: __( 'Show release list', 'knowall-child' ),
						help: __( 'Lists recent releases inside each category card.', 'knowall-child' ),
						checked: attributes.showArticleList,
						onChange: function( value ) {
							setAttributes( { showArticleList: value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					attributes.showArticleList && h(
						Fragment,
						null,
						h( RangeControl, {
							label: __( 'Number of Releases', 'knowall-child' ),
							help: __( 'Number of releases to display for each category.', 'knowall-child' ),
							value: attributes.numArticles,
							onChange: function( value ) {
								setAttributes( { numArticles: value } );
							},
							min: 1,
							max: 20,
							__nextHasNoMarginBottom: true
						} ),
						h( ToggleControl, {
							label: __( 'Show "View All" Link', 'knowall-child' ),
							help: __( 'Display a link to view all releases in the category.', 'knowall-child' ),
							checked: attributes.showViewAllLink,
							onChange: function( value ) {
								setAttributes( { showViewAllLink: value } );
							},
							__nextHasNoMarginBottom: true
						} ),
						h( ToggleControl, {
							label: __( 'Use Global Sorting', 'knowall-child' ),
							help: attributes.useGlobalSorting
								? __( 'Using the site-wide release sort order.', 'knowall-child' )
								: __( 'Using a sort order set for this block only.', 'knowall-child' ),
							checked: attributes.useGlobalSorting,
							onChange: function( value ) {
								setAttributes( { useGlobalSorting: value } );
							},
							__nextHasNoMarginBottom: true
						} ),
						// the per-block sort controls only take effect when global
						// sorting is off, so they are hidden rather than shown as no-ops
						! attributes.useGlobalSorting && h(
							Fragment,
							null,
							h( SelectControl, {
								label: __( 'Sort by', 'knowall-child' ),
								value: attributes.articleSortBy,
								options: [
									{ label: __( 'Date', 'knowall-child' ), value: 'date' },
									{ label: __( 'Last modified', 'knowall-child' ), value: 'modified' },
									{ label: __( 'Title', 'knowall-child' ), value: 'title' },
									{ label: __( 'Menu order', 'knowall-child' ), value: 'menu_order' }
								],
								onChange: function( value ) {
									setAttributes( { articleSortBy: value } );
								},
								__nextHasNoMarginBottom: true
							} ),
							h( SelectControl, {
								label: __( 'Sort order', 'knowall-child' ),
								value: attributes.articleSortOrder,
								options: [
									{ label: __( 'Descending', 'knowall-child' ), value: 'desc' },
									{ label: __( 'Ascending', 'knowall-child' ), value: 'asc' }
								],
								onChange: function( value ) {
									setAttributes( { articleSortOrder: value } );
								},
								__nextHasNoMarginBottom: true
							} )
						)
					)
				),

				h(
					PanelBody,
					{ title: __( 'Categories', 'knowall-child' ), initialOpen: false },
					h(
						'p',
						{ className: 'release-card-picker__help' },
						__( 'Uncheck to hide a category. Use the arrows to reorder cards.', 'knowall-child' )
					),
					h( CategoryPicker, {
						attributes: attributes,
						setAttributes: setAttributes
					} )
				)
			);

			var toolbar = h(
				BlockControls,
				{ group: 'block' },
				HeadingLevelDropdown && h( HeadingLevelDropdown, {
					value: attributes.headingLevel,
					options: [ 2, 3, 4, 5, 6 ],
					onChange: function( value ) {
						setAttributes( { headingLevel: value } );
					}
				} )
			);

			return h(
				Fragment,
				null,
				toolbar,
				inspector,
				h(
					'div',
					blockProps,
					h( ServerSideRender, {
						block: 'knowall-child/release-card',
						attributes: attributes,
						EmptyResponsePlaceholder: EmptyPreview
					} )
				)
			);
		},

		// Server rendered on the frontend too, so nothing is saved to post content.
		save: function() {
			return null;
		}
	} );

} )( window.wp );
