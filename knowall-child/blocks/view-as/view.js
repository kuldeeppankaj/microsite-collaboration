/**
 * Viewing As Switcher - responsive behaviour.
 *
 * The control is a <details> rendered with the open attribute, because a closed
 * <details> shows only its <summary> and no CSS on the other children can
 * override that. Desktop therefore needs it open to display the pill row.
 *
 * This script closes it below the breakpoint, where it becomes a dropdown, and
 * re-opens it above. With JavaScript unavailable the control stays open, which
 * degrades to the full row rather than to something unusable.
 */
( function() {
	'use strict';

	// must match the breakpoint in style.css
	var MOBILE = '(max-width: 900px)';

	function sync( details, isMobile ) {
		if ( isMobile ) {
			/**
			 * Collapse it, but only the first time the viewport becomes narrow -
			 * otherwise a resize while the user has it open would slam it shut
			 * under them.
			 */
			if ( details.getAttribute( 'data-va-collapsed' ) !== '1' ) {
				details.open = false;
				details.setAttribute( 'data-va-collapsed', '1' );
			}
			return;
		}

		// desktop: always open, and clear the flag so returning to mobile collapses again
		details.open = true;
		details.removeAttribute( 'data-va-collapsed' );
	}

	function init() {
		var all = document.querySelectorAll( '.company-view-as' );

		if ( ! all.length || ! window.matchMedia ) {
			return;
		}

		var mq = window.matchMedia( MOBILE );

		function apply() {
			Array.prototype.forEach.call( all, function( details ) {
				sync( details, mq.matches );
			} );
		}

		apply();

		// react to rotation and window resizing
		if ( mq.addEventListener ) {
			mq.addEventListener( 'change', apply );
		} else if ( mq.addListener ) {
			// Safari < 14
			mq.addListener( apply );
		}

		/**
		 * On desktop the summary is not a control, so a click on it must not
		 * toggle the element shut. pointer-events in CSS covers mouse input;
		 * this also covers keyboard activation of the summary.
		 */
		Array.prototype.forEach.call( all, function( details ) {
			var summary = details.querySelector( '.company-view-as__summary' );

			if ( ! summary ) {
				return;
			}

			summary.addEventListener( 'click', function( event ) {
				if ( ! mq.matches ) {
					event.preventDefault();
				}
			} );
		} );

		/**
		 * Close the dropdown when the user clicks away or presses Escape -
		 * expected of a dropdown, and <details> does not do it natively.
		 */
		document.addEventListener( 'click', function( event ) {
			if ( ! mq.matches ) {
				return;
			}

			Array.prototype.forEach.call( all, function( details ) {
				if ( details.open && ! details.contains( event.target ) ) {
					details.open = false;
				}
			} );
		} );

		document.addEventListener( 'keydown', function( event ) {
			if ( event.key !== 'Escape' || ! mq.matches ) {
				return;
			}

			Array.prototype.forEach.call( all, function( details ) {
				if ( details.open ) {
					details.open = false;

					var summary = details.querySelector( '.company-view-as__summary' );

					if ( summary ) {
						summary.focus();
					}
				}
			} );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}

} )();
