<?php
/**
* Document_Library_Helpers
*
* File type classification and icon markup for the Document Library block.
* Kept separate from the renderer so the same rules drive the frontend, the
* editor preview data and any future block that lists files.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'Document_Library_Helpers' ) ){

	class Document_Library_Helpers {

		/**
		* How each extension is previewed in the popup.
		*
		*   image  - an <img>, so it scales and respects orientation
		*   video  - a <video controls>, which an iframe would strip
		*   audio  - an <audio controls>
		*   frame  - an <iframe>: the browser's own viewer (PDF, TXT, HTML)
		*   file   - cannot be embedded; the popup offers a download instead
		*
		* Office formats are deliberately 'file'. No browser renders .doc or
		* .xls inline - pointing an iframe at one either downloads it or shows
		* a blank frame, so the popup shows a download card instead.
		*
		* @return (Array) extension => preview mode
		*/
		public static function get_type_map(){
			$map = array(
				//images
				'jpg'  => 'image',
				'jpeg' => 'image',
				'png'  => 'image',
				'gif'  => 'image',
				'webp' => 'image',
				'avif' => 'image',
				'svg'  => 'image',
				'bmp'  => 'image',
				'ico'  => 'image',

				//video
				'mp4'  => 'video',
				'm4v'  => 'video',
				'webm' => 'video',
				'ogv'  => 'video',
				'mov'  => 'video',
				'avi'  => 'video',
				'mpg'  => 'video',
				'mpeg' => 'video',
				'wmv'  => 'video',
				'flv'  => 'video',
				'mkv'  => 'video',

				//audio
				'mp3'  => 'audio',
				'wav'  => 'audio',
				'ogg'  => 'audio',
				'm4a'  => 'audio',

				//browser can render these itself
				'pdf'  => 'frame',
				'txt'  => 'frame',
				'csv'  => 'frame',
				'html' => 'frame',
				'htm'  => 'frame',

				/**
				* Office formats open in the popup too. No browser renders these
				* natively, so they are routed through a remote viewer - see
				* get_embed_url(). That viewer needs a publicly reachable URL, so
				* on a local or password-protected site the frame will stay blank
				* and the popup shows a note instead.
				*/
				'doc'  => 'office',
				'docx' => 'office',
				'xls'  => 'office',
				'xlsx' => 'office',
				'ppt'  => 'office',
				'pptx' => 'office',
				'odt'  => 'office',
				'ods'  => 'office',
				'odp'  => 'office',

				//archives genuinely cannot be shown - nothing can render them
				'zip'  => 'file',
				'rar'  => 'file',
				'7z'   => 'file',
			);

			return apply_filters( 'document_library_type_map', $map );
		}

		/**
		* Resolve the preview mode for a file extension.
		* Unknown extensions fall back to 'file', so a new upload type degrades
		* to a download rather than a blank frame.
		* @param (String) $ext The file extension, without the dot
		* @return (String) One of image, video, audio, frame, file
		*/
		public static function get_preview_mode( $ext ){
			$ext = strtolower( ltrim( (string) $ext, '.' ) );
			$map = self::get_type_map();

			return isset( $map[ $ext ] ) ? $map[ $ext ] : 'file';
		}

		/**
		* The URL the popup iframe should load for a file.
		*
		* Most modes point straight at the file. Office formats cannot be
		* rendered by any browser, so they go through Microsoft's Office viewer,
		* which converts the document server side and returns an embeddable page.
		*
		* That service must be able to fetch the file, which means the URL has to
		* be publicly reachable - a localhost install, a site behind HTTP auth, or
		* a private network will return a blank frame. Filterable so a site can
		* swap in a different viewer (or its own converter):
		*
		*   add_filter( 'document_library_embed_url', function( $url, $file, $mode ){ ... }, 10, 3 );
		*
		* @param (String) $url The file URL
		* @param (String) $mode The preview mode
		* @return (String) The URL to load in the iframe
		*/
		public static function get_embed_url( $url, $mode ){
			$embed = $url;

			if( 'office' === $mode ){
				$embed = 'https://view.officeapps.live.com/op/embed.aspx?src=' . rawurlencode( $url );
			}

			return apply_filters( 'document_library_embed_url', $embed, $url, $mode );
		}

		/**
		* Whether a URL is reachable by an external service.
		* Used to warn, rather than silently showing an empty Office frame.
		* @param (String) $url The file URL
		* @return (Bool) True when the host looks publicly resolvable
		*/
		public static function is_publicly_reachable( $url ){
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

			if( '' === $host ){
				return false;
			}

			//loopback and the reserved .test/.local development suffixes
			if( in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) ){
				return false;
			}

			if( preg_match( '/\.(test|local|localhost|invalid|example)$/', $host ) ){
				return false;
			}

			//private IPv4 ranges
			if( filter_var( $host, FILTER_VALIDATE_IP ) && !filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ){
				return false;
			}

			return true;
		}

		/**
		* A short human label for a file type, shown on the card.
		* @param (String) $ext The file extension
		* @return (String) Label
		*/
		public static function get_type_label( $ext ){
			$ext = strtolower( ltrim( (string) $ext, '.' ) );

			$labels = array(
				'pdf'  => __( 'PDF', 'knowall-child' ),
				'doc'  => __( 'Document', 'knowall-child' ),
				'docx' => __( 'Document', 'knowall-child' ),
				'xls'  => __( 'Spreadsheet', 'knowall-child' ),
				'xlsx' => __( 'Spreadsheet', 'knowall-child' ),
				'ppt'  => __( 'Presentation', 'knowall-child' ),
				'pptx' => __( 'Presentation', 'knowall-child' ),
				'odt'  => __( 'Document', 'knowall-child' ),
				'ods'  => __( 'Spreadsheet', 'knowall-child' ),
				'odp'  => __( 'Presentation', 'knowall-child' ),
				'txt'  => __( 'Text', 'knowall-child' ),
				'csv'  => __( 'Spreadsheet', 'knowall-child' ),
				'zip'  => __( 'Archive', 'knowall-child' ),
			);

			if( isset( $labels[ $ext ] ) ){
				return $labels[ $ext ];
			}

			$mode = self::get_preview_mode( $ext );

			switch( $mode ){
				case 'image':
					return __( 'Image', 'knowall-child' );
				case 'video':
					return __( 'Video', 'knowall-child' );
				case 'audio':
					return __( 'Audio', 'knowall-child' );
			}

			return strtoupper( $ext );
		}

		/**
		* Icon markup for a card, chosen by preview mode so the glyph matches
		* what opening the item will do.
		* @param (String) $ext The file extension
		* @return (String) Inline SVG markup
		*/
		public static function get_icon( $ext ){
			$mode = self::get_preview_mode( $ext );

			$paths = array(
				//play triangle
				'video' => '<path d="M8 5v14l11-7z"/>',
				//speaker
				'audio' => '<path d="M3 9v6h4l5 5V4L7 9H3zm13.5 3a4.5 4.5 0 0 0-2.5-4v8a4.5 4.5 0 0 0 2.5-4z"/>',
				//picture
				'image' => '<path d="M21 19V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2zM8.5 13.5l2 2.5 3.5-4.5 4.5 6H5l3.5-4z"/>',
				//grid, for the screen-by-screen style walkthroughs
				'frame' => '<path d="M3 3h8v8H3V3zm10 0h8v8h-8V3zM3 13h8v8H3v-8zm10 0h8v8h-8v-8z"/>',
				//lined document, for Word/Excel/PowerPoint
				'office' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm0 2.5L18.5 9H14V4.5zM8 13h8v1.5H8V13zm0 3.5h8V18H8v-1.5z"/>',
				//same glyph for locally rendered documents
				'local'  => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm0 2.5L18.5 9H14V4.5zM8 13h8v1.5H8V13zm0 3.5h8V18H8v-1.5z"/>',
			);

			//document sheet with a folded corner
			$default = '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm0 2.5L18.5 9H14V4.5zM8 13h8v1.5H8V13zm0 3.5h8V18H8v-1.5z"/>';

			$path = isset( $paths[ $mode ] ) ? $paths[ $mode ] : $default;

			return '<svg class="document-library__icon-svg" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . $path . '</svg>';
		}

		/**
		* Normalize one saved item into the shape the renderer consumes.
		*
		* Every field is re-derived from the attachment when the ID still
		* resolves, so a file renamed or replaced in the media library stays
		* correct without re-saving the block. Items whose attachment has been
		* deleted return null and are dropped - otherwise the card would link to
		* nothing.
		*
		* @param (Array) $item The saved item
		* @return (Array|null) Normalized item, or null when unusable
		*/
		public static function normalize_item( $item ){
			if( empty( $item ) || !is_array( $item ) ){
				return null;
			}

			$id  = isset( $item['id'] ) ? absint( $item['id'] ) : 0;
			$url = isset( $item['url'] ) ? esc_url_raw( (string) $item['url'] ) : '';

			//an attachment id is authoritative; re-resolve everything from it
			if( $id > 0 ){
				$resolved = wp_get_attachment_url( $id );

				//deleted from the media library - drop the card
				if( !$resolved ){
					return null;
				}

				$url = $resolved;
			}

			if( empty( $url ) ){
				return null;
			}

			//title: the editor's override wins, then the attachment, then the filename
			$title = isset( $item['title'] ) ? sanitize_text_field( (string) $item['title'] ) : '';

			if( '' === trim( $title ) && $id > 0 ){
				$title = get_the_title( $id );
			}

			if( '' === trim( $title ) ){
				$title = wp_basename( parse_url( $url, PHP_URL_PATH ) );
			}

			$subtitle = isset( $item['subtitle'] ) ? sanitize_text_field( (string) $item['subtitle'] ) : '';

			//extension from the URL path, never from a query string
			$ext = strtolower( pathinfo( (string) parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );

			$mode = self::get_preview_mode( $ext );

			/**
			* Office Open XML files can be rendered by this server, which works
			* on a local domain and keeps the file private. When we have an
			* attachment id and the format is one we can parse, switch to the
			* 'local' mode and let the popup fetch the HTML from our own REST
			* route instead of a third party viewer.
			*/
			$rest = '';

			if( 'office' === $mode && $id > 0 ){
				require_once dirname( __FILE__ ) . '/class-document-library-docx.php';

				if( Document_Library_Docx::can_render( $ext ) ){
					$mode = 'local';
					$rest = rest_url( 'knowall-child/v1/document-preview/' . $id );
				}
			}

			return array(
				'id'        => $id,
				'url'       => $url,
				'embed_url' => self::get_embed_url( $url, $mode ),
				'rest_url'  => $rest,
				'title'     => $title,
				'subtitle'  => $subtitle,
				'ext'       => $ext,
				'mode'      => $mode,
				'label'     => self::get_type_label( $ext ),
				//only a remote office frame depends on outside reachability
				'reachable' => ( 'office' !== $mode ) || self::is_publicly_reachable( $url ),
			);
		}

		/**
		* Normalize and filter a saved items array.
		* @param (Array) $items Saved items
		* @return (Array) Usable items
		*/
		public static function normalize_items( $items ){
			if( empty( $items ) || !is_array( $items ) ){
				return array();
			}

			$out = array();

			foreach( $items as $item ){
				$normalized = self::normalize_item( $item );

				if( $normalized ){
					$out[] = $normalized;
				}
			}

			return $out;
		}

	}
}
