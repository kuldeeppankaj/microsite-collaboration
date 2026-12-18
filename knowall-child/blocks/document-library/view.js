/**
 * Document Library - frontend popup viewer.
 *
 * Plain ES5, no dependencies. Each card is a real link to its file, so the
 * block works with JavaScript disabled; this script intercepts the click and
 * opens the file in a dialog instead.
 *
 * Accessibility: the dialog traps Tab, closes on Escape, restores focus to the
 * card that opened it, and hides page scroll while open.
 */
( function() {
	'use strict';

	var FOCUSABLE = 'a[href], button:not([disabled]), input, select, textarea, [tabindex]:not([tabindex="-1"])';

	// wp_localize_script provides these; fall back so a missed enqueue cannot
	// throw and take the whole popup down
	var l10n = window.docLibraryL10n || {
		noPreview: 'Preview is not available for this file type.',
		notReachable: 'This document cannot be previewed because the site is not publicly reachable.',
		loading: 'Loading document…',
		loadFailed: 'The document could not be loaded.'
	};

	/**
	 * Build the viewer element for a file.
	 *
	 * An iframe is used for anything the browser can render itself (PDF, TXT,
	 * CSV, HTML) and for Office files, which go through a remote viewer that
	 * converts them to an embeddable page. Images and video get their own tags:
	 * an iframe would strip native video controls and would not scale an image
	 * to the dialog. Archives have no renderer at all, so those show a note.
	 */
	function buildViewer( data ) {
		var wrap = document.createElement( 'div' );
		wrap.className = 'document-library__viewer document-library__viewer--' + data.mode;

		if ( data.mode === 'image' ) {
			var img = document.createElement( 'img' );
			img.src = data.url;
			img.alt = data.title;
			img.className = 'document-library__viewer-image';
			wrap.appendChild( img );
			return wrap;
		}

		if ( data.mode === 'video' ) {
			var video = document.createElement( 'video' );
			video.src = data.url;
			video.controls = true;
			video.preload = 'metadata';
			video.className = 'document-library__viewer-video';

			/**
			 * Strip the browser's own download and picture-in-picture entries
			 * from the native controls menu. Chrome and Edge read
			 * controlsList/disablePictureInPicture; other engines ignore them and
			 * simply keep their default menu.
			 */
			video.setAttribute( 'controlsList', 'nodownload noplaybackrate' );
			video.setAttribute( 'disablePictureInPicture', '' );
			video.setAttribute( 'disableRemotePlayback', '' );

			// right-click also offers Save video as
			video.addEventListener( 'contextmenu', function( event ) {
				event.preventDefault();
			} );

			wrap.appendChild( video );
			return wrap;
		}

		if ( data.mode === 'audio' ) {
			var audio2 = document.createElement( 'audio' );
			audio2.src = data.url;
			audio2.controls = true;
			audio2.className = 'document-library__viewer-audio';
			audio2.setAttribute( 'controlsList', 'nodownload noplaybackrate' );
			audio2.setAttribute( 'disableRemotePlayback', '' );

			audio2.addEventListener( 'contextmenu', function( event ) {
				event.preventDefault();
			} );

			wrap.appendChild( audio2 );
			return wrap;
		}

		// 'local' means this server can render the document itself - fetch the
		// HTML from our own REST route. Keeps the file private and works on a
		// local domain that a remote viewer cannot reach.
		if ( data.mode === 'local' ) {
			var holder = document.createElement( 'div' );
			holder.className = 'document-library__viewer-document';
			holder.textContent = l10n.loading;
			wrap.appendChild( holder );

			window.fetch( data.rest, { credentials: 'same-origin' } )
				.then( function( response ) {
					if ( ! response.ok ) {
						throw new Error( 'HTTP ' + response.status );
					}
					return response.json();
				} )
				.then( function( payload ) {
					if ( payload && payload.html ) {
						// server-generated markup from a fixed allowlist of tags
						holder.innerHTML = payload.html;
					} else {
						holder.textContent = l10n.noPreview;
					}
				} )
				.catch( function() {
					holder.textContent = l10n.loadFailed;
				} );

			return wrap;
		}

		// 'frame' loads the file directly; 'office' loads it through the remote
		// viewer, whose URL the server put in data-dl-embed
		if ( data.mode === 'frame' || data.mode === 'office' ) {
			// an office frame needs the file to be fetchable from the internet
			if ( data.mode === 'office' && ! data.reachable ) {
				wrap.appendChild( buildNote( l10n.notReachable ) );
				return wrap;
			}

			/**
			 * 'office' goes through the remote viewer, whose URL the server put
			 * in data-dl-embed. Everything else loads the file directly.
			 *
			 * Note the test is on the MODE, not on data.embed: the server sets
			 * data-dl-embed for every item, and for a direct file it is simply
			 * the file URL - so `! data.embed` is never true and cannot be used
			 * to tell the two paths apart.
			 */
			var isOffice = ( data.mode === 'office' );
			var src = isOffice ? data.embed : data.url;

			/**
			 * Chrome and Edge render PDFs in a built-in viewer that has its own
			 * download and print buttons. Those are browser chrome rather than
			 * markup, so no attribute or CSS removes them - the one lever is the
			 * PDF open parameters, where toolbar=0 hides the bar.
			 *
			 * Scoped to .pdf: these are PDF-only parameters, so appending them to
			 * a txt or csv just puts a meaningless fragment in the URL.
			 *
			 * Support is not guaranteed. Firefox's PDF.js ignores it, and recent
			 * Chrome builds have reduced what the parameters affect, so the
			 * toolbar may still appear. It is a best effort, not a guarantee -
			 * only serving files through a PHP proxy actually prevents downloads.
			 */
			if ( ! isOffice && /\.pdf(\?|$)/i.test( data.url.split( '#' )[ 0 ] ) ) {
				src += ( src.indexOf( '#' ) === -1 ? '#' : '&' ) +
					'toolbar=0&navpanes=0&statusbar=0&view=FitH';
			}

			var frame = document.createElement( 'iframe' );
			frame.src = src;
			frame.title = data.title;
			frame.className = 'document-library__viewer-frame';
			frame.setAttribute( 'loading', 'lazy' );

			/**
			 * No sandbox attribute.
			 *
			 * Sandboxing looked like a way to block downloads started inside the
			 * frame, but Chrome's PDF viewer is an internal plugin that a
			 * sandboxed frame is not allowed to instantiate - the result is
			 * "This page has been blocked by Chrome" instead of the document.
			 * Losing the preview entirely is far worse than a visible download
			 * button, so the attribute is deliberately absent.
			 */

			wrap.appendChild( frame );
			return wrap;
		}

		// mode === 'file' - archives and unknown types have no renderer at all
		wrap.appendChild( buildNote(
			data.label ? data.label + ' — ' + l10n.noPreview : l10n.noPreview
		) );

		return wrap;
	}

	/**
	 * A plain message panel. Used when nothing can be rendered - deliberately
	 * has no download control, since files are view-only.
	 */
	function buildNote( message ) {
		var note = document.createElement( 'div' );
		note.className = 'document-library__viewer-fallback';

		var text = document.createElement( 'p' );
		text.className = 'document-library__viewer-fallback-text';
		text.textContent = message;
		note.appendChild( text );

		return note;
	}

	/**
	 * Wire up one block instance.
	 */
	function initBlock( block ) {
		if ( block.getAttribute( 'data-dl-ready' ) === '1' ) {
			return;
		}
		block.setAttribute( 'data-dl-ready', '1' );

		// new-tab mode keeps the plain links - nothing to intercept
		if ( block.getAttribute( 'data-open-in' ) !== 'popup' ) {
			return;
		}

		var dialog = block.querySelector( '[data-dl-dialog]' );

		if ( ! dialog ) {
			return;
		}

		var body = dialog.querySelector( '[data-dl-body]' );
		var title = dialog.querySelector( '.document-library__modal-title' );
		var closeBtn = dialog.querySelector( '.document-library__close' );
		var lastFocused = null;

		function open( card ) {
			var data = {
				url: card.getAttribute( 'href' ),
				embed: card.getAttribute( 'data-dl-embed' ) || '',
				rest: card.getAttribute( 'data-dl-rest' ) || '',
				mode: card.getAttribute( 'data-dl-mode' ) || 'file',
				title: card.getAttribute( 'data-dl-title' ) || '',
				ext: card.getAttribute( 'data-dl-ext' ) || '',
				label: card.getAttribute( 'data-dl-label' ) || '',
				reachable: card.getAttribute( 'data-dl-reachable' ) !== '0'
			};

			lastFocused = card;

			title.textContent = data.title;

			// replace any previous viewer - this also stops a playing video
			body.innerHTML = '';
			body.appendChild( buildViewer( data ) );

			dialog.removeAttribute( 'hidden' );
			document.documentElement.classList.add( 'document-library-open' );

			// focus the close button so Escape and Tab are immediately in scope
			if ( closeBtn ) {
				closeBtn.focus();
			}
		}

		function close() {
			dialog.setAttribute( 'hidden', '' );
			document.documentElement.classList.remove( 'document-library-open' );

			// clearing the body stops video/audio playback
			body.innerHTML = '';

			if ( lastFocused ) {
				lastFocused.focus();
				lastFocused = null;
			}
		}

		// open on card click; modified clicks fall through to the browser so
		// ctrl/cmd-click and middle-click still open a new tab
		block.addEventListener( 'click', function( event ) {
			var card = event.target.closest( '.document-library__card' );

			if ( ! card || ! block.contains( card ) ) {
				return;
			}

			if ( event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0 ) {
				return;
			}

			event.preventDefault();
			open( card );
		} );

		// backdrop and close button
		dialog.addEventListener( 'click', function( event ) {
			if ( event.target.closest( '[data-dl-close]' ) ) {
				event.preventDefault();
				close();
			}
		} );

		// Escape to close, Tab trapped inside the dialog
		dialog.addEventListener( 'keydown', function( event ) {
			if ( event.key === 'Escape' ) {
				event.preventDefault();
				close();
				return;
			}

			if ( event.key !== 'Tab' ) {
				return;
			}

			var focusable = Array.prototype.filter.call(
				dialog.querySelectorAll( FOCUSABLE ),
				function( el ) {
					return el.offsetParent !== null;
				}
			);

			if ( ! focusable.length ) {
				return;
			}

			var first = focusable[ 0 ];
			var last = focusable[ focusable.length - 1 ];

			if ( event.shiftKey && document.activeElement === first ) {
				event.preventDefault();
				last.focus();
			} else if ( ! event.shiftKey && document.activeElement === last ) {
				event.preventDefault();
				first.focus();
			}
		} );
	}

	function init() {
		var blocks = document.querySelectorAll( '.document-library' );
		Array.prototype.forEach.call( blocks, initBlock );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}

	// re-scan for blocks added later (query loops, AJAX filters)
	if ( window.MutationObserver ) {
		new window.MutationObserver( function() {
			init();
		} ).observe( document.body, { childList: true, subtree: true } );
	}

} )();
