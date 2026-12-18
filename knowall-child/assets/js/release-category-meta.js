/**
 * Release category meta: media picker for the category image, inline SVG
 * preview and the icon colour picker.
 *
 * Scoped to its own element IDs so it never collides with the Heroic KB
 * category meta script, which binds to #meta-image and friends.
 */
( function( $ ) {
	'use strict';

	var mediaFrame;

	$( function() {
		var $preview     = $( '#release-meta-image-preview' );
		var $svgPreview  = $( '#release-svg-preview' );
		var $imageField  = $( '#release-meta-image' );
		var $svgField    = $( '#release-meta-svg' );
		var $colorField  = $( '#release-meta-svg-color' );
		var $chooseBtn   = $( '#release-meta-image-button' );
		var $removeBtn   = $( '#release-meta-image-remove' );

		if ( ! $imageField.length ) {
			return;
		}

		// Colour picker, applied live to any inline SVG in the preview.
		if ( $colorField.length && $.fn.wpColorPicker ) {
			$colorField.wpColorPicker( {
				change: function( event, ui ) {
					applySvgColor( ui.color.toString() );
				},
				clear: function() {
					applySvgColor( '' );
				}
			} );
		}

		/**
		 * Paint the inline SVG preview with the chosen colour and mirror the
		 * result back into the hidden field, so the saved markup carries it.
		 */
		function applySvgColor( color ) {
			var $svg = $svgPreview.find( 'svg' );

			if ( ! $svg.length ) {
				return;
			}

			if ( color ) {
				$svg.css( 'stroke', color );
			} else {
				$svg.css( 'stroke', '' );
			}

			$svgField.val( $svgPreview.html().trim() );
		}

		// Open the media library and take the chosen attachment.
		$chooseBtn.on( 'click', function( event ) {
			event.preventDefault();

			if ( mediaFrame ) {
				mediaFrame.open();
				return;
			}

			mediaFrame = wp.media( {
				title: releaseCategoryMeta.title,
				button: { text: releaseCategoryMeta.button },
				library: { type: 'image' },
				multiple: false
			} );

			mediaFrame.on( 'select', function() {
				var attachment = mediaFrame.state().get( 'selection' ).first().toJSON();
				var thumbUrl   = attachment.url;

				if ( attachment.sizes && attachment.sizes.thumbnail ) {
					thumbUrl = attachment.sizes.thumbnail.url;
				}

				$imageField.val( attachment.id );
				$preview.attr( 'src', thumbUrl ).show();

				// An uploaded image wins over an inline SVG, so clear the icon.
				$svgField.val( '' );
				$svgPreview.empty();
			} );

			mediaFrame.open();
		} );

		// Clear both the uploaded image and any inline SVG icon.
		$removeBtn.on( 'click', function( event ) {
			event.preventDefault();

			$imageField.val( '' );
			$preview.attr( 'src', releaseCategoryMeta.noImage ).show();

			$svgField.val( '' );
			$svgPreview.empty();
		} );

		// Reset the fields after the Add New form is submitted via ajax.
		$( document ).ajaxComplete( function( event, xhr, settings ) {
			if ( ! settings || ! settings.data || settings.data.indexOf( 'action=add-tag' ) === -1 ) {
				return;
			}

			$imageField.val( '' );
			$svgField.val( '' );
			$svgPreview.empty();
			$preview.attr( 'src', releaseCategoryMeta.noImage );
		} );
	} );

} )( jQuery );
