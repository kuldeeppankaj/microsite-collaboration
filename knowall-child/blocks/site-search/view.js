/**
 * Site Search - live suggestions.
 *
 * Plain ES5, no dependencies. Each block instance reads its own settings from
 * the data-site-search attribute, so several can coexist on a page.
 *
 * The form is a real GET form to the site's search page, so pressing Enter
 * works with JavaScript disabled and the live panel is an enhancement.
 */
( function() {
	'use strict';

	// how long to wait after the last keystroke before querying
	var DEBOUNCE = 250;

	/**
	 * Escape text before it goes into innerHTML. Titles and excerpts come from
	 * the database, and a post titled with a script tag must not execute.
	 */
	function esc( text ) {
		var div = document.createElement( 'div' );
		div.textContent = text == null ? '' : String( text );
		return div.innerHTML;
	}

	function initBlock( block ) {
		if ( block.getAttribute( 'data-ss-ready' ) === '1' ) {
			return;
		}
		block.setAttribute( 'data-ss-ready', '1' );

		var config;

		try {
			config = JSON.parse( block.getAttribute( 'data-site-search' ) || '{}' );
		} catch ( e ) {
			return;
		}

		if ( ! config.endpoint ) {
			return;
		}

		var input = block.querySelector( '[data-ss-input]' );
		var panel = block.querySelector( '[data-ss-results]' );
		var status = block.querySelector( '[data-ss-status]' );
		var typeSelect = block.querySelector( '[data-ss-type]' );

		if ( ! input || ! panel ) {
			return;
		}

		var timer = null;
		var controller = null;
		var lastQuery = '';

		function announce( message ) {
			if ( status ) {
				status.textContent = message;
			}
		}

		function close() {
			panel.setAttribute( 'hidden', '' );
			panel.innerHTML = '';
			input.setAttribute( 'aria-expanded', 'false' );
		}

		function open() {
			panel.removeAttribute( 'hidden' );
			input.setAttribute( 'aria-expanded', 'true' );
		}

		/**
		 * A message panel, using the plugin's own no-results structure so the
		 * generated stylesheet styles it without extra rules.
		 */
		function renderMessage( message ) {
			panel.innerHTML =
				'<div class="heroickb-searchresult__noresults">' +
					'<div class="heroickb-searchresult__noresults-content">' +
						'<div class="heroickb-searchresult__noresults-title">' + esc( message ) + '</div>' +
					'</div>' +
				'</div>';
			open();
		}

		function render( data ) {
			if ( ! data || ! data.total ) {
				renderMessage( config.i18n.noResults );
				announce( config.i18n.noResults );
				return;
			}

			var html = '';

			// taxonomy terms first: they are broader than any single post
			if ( config.terms && data.terms && data.terms.length ) {
				if ( config.headings ) {
					html += '<div class="site-search__heading">' + esc( config.i18n.categories ) + '</div>';
				}

				html += '<ul class="site-search__group">';

				data.terms.forEach( function( term ) {
					/**
					 * A term matched on its description carries an excerpt, so the
					 * row shows why it matched. Those rows cannot use the one-line
					 * flex layout, hence the separate class.
					 */
					var hasExcerpt = config.excerpt && term.excerpt;

					html += '<li class="heroickb-sb-searchresult_wo_icon' +
						( hasExcerpt ? '' : ' site-search__item--term' ) + '" role="option">' +
						'<a href="' + esc( term.url ) + '">' +
							'<span class="heroickb-sb-searchresult_wo_icon__title">' + esc( term.title ) + '</span>';

					if ( hasExcerpt ) {
						html += '<span class="heroickb-sb-searchresult_wo_icon__excerpt">' + esc( term.excerpt ) + '</span>';
					}

					html += '<span class="site-search__meta">' + esc( term.label ) + '</span>' +
						'</a>' +
					'</li>';
				} );

				html += '</ul>';
			}

			( data.groups || [] ).forEach( function( group ) {
				if ( ! group.items || ! group.items.length ) {
					return;
				}

				if ( config.headings ) {
					html += '<div class="site-search__heading">' + esc( group.label ) + '</div>';
				}

				html += '<ul class="site-search__group">';

				group.items.forEach( function( item ) {
					html += '<li class="heroickb-sb-searchresult_wo_icon" role="option">' +
						'<a href="' + esc( item.url ) + '">' +
							'<span class="heroickb-sb-searchresult_wo_icon__title">' + esc( item.title ) + '</span>';

					if ( config.excerpt && item.excerpt ) {
						html += '<span class="heroickb-sb-searchresult_wo_icon__excerpt">' + esc( item.excerpt ) + '</span>';
					}

					// the type label is useful when headings are switched off
					if ( ! config.headings ) {
						html += '<span class="site-search__meta">' + esc( group.label ) + '</span>';
					}

					html += '</a></li>';
				} );

				html += '</ul>';
			} );

			if ( data.results_url ) {
				html += '<ul class="site-search__group"><li class="heroickb-sb-showall">' +
					'<a href="' + esc( data.results_url ) + '">' + esc( config.i18n.viewAll ) + '</a>' +
				'</li></ul>';
			}

			panel.innerHTML = html;
			open();

			announce( config.i18n.resultCount.replace( '%d', data.total ) );
		}

		function query( term ) {
			// abort a request already in flight, so a slow early response
			// cannot overwrite the results of a later keystroke
			if ( controller ) {
				controller.abort();
			}

			controller = window.AbortController ? new window.AbortController() : null;

			var url = config.endpoint +
				'?q=' + encodeURIComponent( term ) +
				'&per_group=' + encodeURIComponent( config.perGroup );

			if ( typeSelect && typeSelect.value ) {
				url += '&post_type=' + encodeURIComponent( typeSelect.value );
			}

			var options = {
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': config.nonce }
			};

			if ( controller ) {
				options.signal = controller.signal;
			}

			window.fetch( url, options )
				.then( function( response ) {
					if ( ! response.ok ) {
						throw new Error( 'HTTP ' + response.status );
					}
					return response.json();
				} )
				.then( render )
				.catch( function( error ) {
					// an aborted request is expected, not a failure
					if ( error && error.name === 'AbortError' ) {
						return;
					}
					renderMessage( config.i18n.failed );
				} );
		}

		function schedule() {
			var term = input.value.trim();

			if ( timer ) {
				window.clearTimeout( timer );
			}

			if ( term.length < config.trigger ) {
				close();
				lastQuery = '';
				return;
			}

			// nothing changed, so nothing to re-query
			if ( term === lastQuery ) {
				return;
			}

			lastQuery = term;

			timer = window.setTimeout( function() {
				renderMessage( config.i18n.searching );
				query( term );
			}, DEBOUNCE );
		}

		input.addEventListener( 'input', schedule );

		// re-run when the type filter changes, so results follow it immediately
		if ( typeSelect ) {
			typeSelect.addEventListener( 'change', function() {
				lastQuery = '';
				schedule();
			} );
		}

		// keyboard navigation through the result links
		input.addEventListener( 'keydown', function( event ) {
			if ( event.key === 'Escape' ) {
				close();
				return;
			}

			if ( event.key !== 'ArrowDown' ) {
				return;
			}

			var first = panel.querySelector( '.heroickb-sb-searchresult_wo_icon > a, .heroickb-sb-showall > a' );

			if ( first ) {
				event.preventDefault();
				first.focus();
			}
		} );

		panel.addEventListener( 'keydown', function( event ) {
			if ( event.key === 'Escape' ) {
				close();
				input.focus();
				return;
			}

			if ( event.key !== 'ArrowDown' && event.key !== 'ArrowUp' ) {
				return;
			}

			var links = Array.prototype.slice.call( panel.querySelectorAll( '.heroickb-sb-searchresult_wo_icon > a, .heroickb-sb-showall > a' ) );
			var index = links.indexOf( document.activeElement );

			if ( index === -1 ) {
				return;
			}

			event.preventDefault();

			if ( event.key === 'ArrowDown' ) {
				if ( index < links.length - 1 ) {
					links[ index + 1 ].focus();
				}
				return;
			}

			// ArrowUp from the first result returns to the input
			if ( index === 0 ) {
				input.focus();
			} else {
				links[ index - 1 ].focus();
			}
		} );

		// close when focus or a click leaves the block
		document.addEventListener( 'click', function( event ) {
			if ( ! block.contains( event.target ) ) {
				close();
			}
		} );

		block.addEventListener( 'focusout', function( event ) {
			// relatedTarget is null when focus leaves the document entirely
			if ( event.relatedTarget && ! block.contains( event.relatedTarget ) ) {
				close();
			}
		} );
	}

	function init() {
		Array.prototype.forEach.call(
			document.querySelectorAll( '.site-search[data-site-search]' ),
			initBlock
		);
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}

} )();
