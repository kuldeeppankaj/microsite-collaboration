<?php
/**
* Document_Library_Docx
*
* Renders Office Open XML files (.docx, .xlsx, .pptx) to HTML on this server,
* so the popup can preview them without sending anything to an external
* service - and so previews work on a local domain that Microsoft's viewer
* cannot reach.
*
* These formats are ZIP archives of XML. The document body lives in a known
* path, and its runs of text carry simple formatting attributes. This class
* reads those and emits conservative HTML: paragraphs, headings, bold/italic/
* underline, lists and tables. It is deliberately NOT a full Word renderer -
* no floats, columns, footnotes, or embedded objects. The goal is a readable
* preview, not print fidelity.
*
* The legacy binary formats (.doc, .xls, .ppt) are not ZIP based and cannot be
* parsed this way; those still route through the remote viewer.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'Document_Library_Docx' ) ){

	class Document_Library_Docx {

		//how long a rendered document stays cached
		const CACHE_TTL = DAY_IN_SECONDS;

		//hard ceiling on output, so a huge file cannot exhaust memory
		const MAX_NODES = 4000;

		/**
		* Extensions this class can render locally.
		* @return (Array) Extensions
		*/
		public static function get_supported(){
			return array( 'docx', 'xlsx', 'pptx' );
		}

		/**
		* Whether a file can be rendered by this class.
		* @param (String) $ext File extension
		* @return (Bool) True when supported
		*/
		public static function can_render( $ext ){
			if( !class_exists( 'ZipArchive' ) ){
				return false;
			}

			return in_array( strtolower( (string) $ext ), self::get_supported(), true );
		}

		/**
		* Render an attachment to HTML, cached by attachment id and file mtime -
		* so replacing the file invalidates the cache without any manual purge.
		* @param (Int) $attachment_id The attachment ID
		* @return (String) HTML, or empty string on failure
		*/
		public static function render_attachment( $attachment_id ){
			$attachment_id = absint( $attachment_id );

			if( !$attachment_id ){
				return '';
			}

			$path = get_attached_file( $attachment_id );

			if( !$path || !file_exists( $path ) ){
				return '';
			}

			$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );

			if( !self::can_render( $ext ) ){
				return '';
			}

			$key    = 'dl_docx_' . $attachment_id . '_' . filemtime( $path );
			$cached = get_transient( $key );

			if( false !== $cached ){
				return $cached;
			}

			$html = self::render_file( $path, $ext );

			set_transient( $key, $html, self::CACHE_TTL );

			return $html;
		}

		/**
		* Render a file on disk to HTML.
		* @param (String) $path Absolute path
		* @param (String) $ext File extension
		* @return (String) HTML, or empty string on failure
		*/
		public static function render_file( $path, $ext ){
			$zip = new ZipArchive();

			if( true !== $zip->open( $path ) ){
				return '';
			}

			$html = '';

			switch( $ext ){
				case 'docx':
					$html = self::render_docx( $zip );
					break;
				case 'xlsx':
					$html = self::render_xlsx( $zip );
					break;
				case 'pptx':
					$html = self::render_pptx( $zip );
					break;
			}

			$zip->close();

			return $html;
		}

		/**
		* Load an XML entry from the archive into a DOMDocument.
		* @param (Object) $zip Open ZipArchive
		* @param (String) $entry Entry path inside the archive
		* @return (Object|null) DOMDocument, or null
		*/
		private static function load_xml( $zip, $entry ){
			$raw = $zip->getFromName( $entry );

			if( false === $raw || '' === $raw ){
				return null;
			}

			$doc = new DOMDocument();

			/**
			* Errors are suppressed and entity loading is left at the PHP 8
			* default (external entities disabled), so a malformed or hostile
			* document cannot emit warnings into the response or reach out over
			* the network.
			*/
			$previous = libxml_use_internal_errors( true );
			$ok       = $doc->loadXML( $raw, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );

			return $ok ? $doc : null;
		}

		/**
		* ---------------------------------------------------------------- DOCX
		*/

		/**
		* Render word/document.xml as HTML.
		* @param (Object) $zip Open ZipArchive
		* @return (String) HTML
		*/
		private static function render_docx( $zip ){
			$doc = self::load_xml( $zip, 'word/document.xml' );

			if( !$doc ){
				return '';
			}

			$xpath = new DOMXPath( $doc );
			$xpath->registerNamespace( 'w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main' );

			$body = $xpath->query( '//w:body' )->item( 0 );

			if( !$body ){
				return '';
			}

			$out   = array();
			$count = 0;

			//list state, so consecutive list paragraphs group into one <ul>
			$in_list = false;

			foreach( $body->childNodes as $node ){
				if( $count++ > self::MAX_NODES ){
					$out[] = '<p class="dl-docx__truncated">' . esc_html__( 'Preview truncated - open the file to see the rest.', 'knowall-child' ) . '</p>';
					break;
				}

				if( XML_ELEMENT_NODE !== $node->nodeType ){
					continue;
				}

				$name = $node->localName;

				if( 'p' === $name ){
					$is_list = self::docx_is_list_item( $node, $xpath );

					if( $is_list && !$in_list ){
						$out[]   = '<ul class="dl-docx__list">';
						$in_list = true;
					} elseif( !$is_list && $in_list ) {
						$out[]   = '</ul>';
						$in_list = false;
					}

					$html = self::docx_paragraph( $node, $xpath, $is_list );

					if( '' !== $html ){
						$out[] = $html;
					}

					continue;
				}

				if( $in_list ){
					$out[]   = '</ul>';
					$in_list = false;
				}

				if( 'tbl' === $name ){
					$out[] = self::docx_table( $node, $xpath );
				}
			}

			if( $in_list ){
				$out[] = '</ul>';
			}

			$html = implode( "\n", array_filter( $out ) );

			return ( '' !== trim( strip_tags( $html ) ) || false !== strpos( $html, '<table' ) )
				? '<div class="dl-docx dl-docx--word">' . $html . '</div>'
				: '';
		}

		/**
		* Whether a paragraph is a list item.
		* @param (Object) $p The w:p node
		* @param (Object) $xpath Configured DOMXPath
		* @return (Bool) True for list items
		*/
		private static function docx_is_list_item( $p, $xpath ){
			return $xpath->query( './w:pPr/w:numPr', $p )->length > 0;
		}

		/**
		* Render one paragraph, mapping Word's heading styles to h2-h4.
		* @param (Object) $p The w:p node
		* @param (Object) $xpath Configured DOMXPath
		* @param (Bool) $is_list Whether to emit an <li>
		* @return (String) HTML
		*/
		private static function docx_paragraph( $p, $xpath, $is_list = false ){
			$inner = self::docx_runs( $p, $xpath );

			//an empty paragraph is spacing in Word; a <br> keeps the rhythm
			if( '' === trim( strip_tags( $inner ) ) ){
				return $is_list ? '' : '<p class="dl-docx__spacer"></p>';
			}

			if( $is_list ){
				return '<li>' . $inner . '</li>';
			}

			//style name, e.g. Heading1 / Title
			$style = '';
			$style_node = $xpath->query( './w:pPr/w:pStyle/@w:val', $p )->item( 0 );

			if( $style_node ){
				$style = strtolower( (string) $style_node->nodeValue );
			}

			if( 'title' === $style ){
				return '<h2 class="dl-docx__title">' . $inner . '</h2>';
			}

			if( preg_match( '/^heading([1-9])$/', $style, $m ) ){
				//Word's Heading1 becomes h2: the dialog title is already the h3
				$level = min( 4, (int) $m[1] + 1 );
				return '<h' . $level . '>' . $inner . '</h' . $level . '>';
			}

			$align = '';
			$jc    = $xpath->query( './w:pPr/w:jc/@w:val', $p )->item( 0 );

			if( $jc && in_array( $jc->nodeValue, array( 'center', 'right' ), true ) ){
				$align = ' style="text-align:' . esc_attr( $jc->nodeValue ) . '"';
			}

			return '<p' . $align . '>' . $inner . '</p>';
		}

		/**
		* Render the runs inside a paragraph, applying inline formatting.
		* @param (Object) $p The w:p node
		* @param (Object) $xpath Configured DOMXPath
		* @return (String) HTML
		*/
		private static function docx_runs( $p, $xpath ){
			$out = '';

			foreach( $xpath->query( './/w:r', $p ) as $run ){
				$text = '';

				foreach( $xpath->query( './w:t | ./w:tab | ./w:br', $run ) as $child ){
					if( 'tab' === $child->localName ){
						$text .= ' ';
						continue;
					}

					if( 'br' === $child->localName ){
						$text .= '<br />';
						continue;
					}

					$text .= esc_html( $child->textContent );
				}

				if( '' === $text ){
					continue;
				}

				//inline formatting - only the safe, common properties
				if( $xpath->query( './w:rPr/w:b', $run )->length ){
					$text = '<strong>' . $text . '</strong>';
				}

				if( $xpath->query( './w:rPr/w:i', $run )->length ){
					$text = '<em>' . $text . '</em>';
				}

				if( $xpath->query( './w:rPr/w:u', $run )->length ){
					$text = '<u>' . $text . '</u>';
				}

				if( $xpath->query( './w:rPr/w:strike', $run )->length ){
					$text = '<s>' . $text . '</s>';
				}

				$out .= $text;
			}

			return $out;
		}

		/**
		* Render a table.
		* @param (Object) $tbl The w:tbl node
		* @param (Object) $xpath Configured DOMXPath
		* @return (String) HTML
		*/
		private static function docx_table( $tbl, $xpath ){
			$rows = '';
			$first = true;

			foreach( $xpath->query( './w:tr', $tbl ) as $tr ){
				$cells = '';
				$tag   = $first ? 'th' : 'td';

				foreach( $xpath->query( './w:tc', $tr ) as $tc ){
					$content = '';

					foreach( $xpath->query( './w:p', $tc ) as $p ){
						$para = self::docx_runs( $p, $xpath );

						if( '' !== trim( strip_tags( $para ) ) ){
							$content .= ( '' === $content ) ? $para : '<br />' . $para;
						}
					}

					$cells .= '<' . $tag . '>' . $content . '</' . $tag . '>';
				}

				if( '' !== $cells ){
					$rows .= '<tr>' . $cells . '</tr>';
				}

				$first = false;
			}

			return ( '' !== $rows ) ? '<table class="dl-docx__table">' . $rows . '</table>' : '';
		}

		/**
		* ---------------------------------------------------------------- XLSX
		*/

		/**
		* Render the first worksheet as a table.
		* @param (Object) $zip Open ZipArchive
		* @return (String) HTML
		*/
		private static function render_xlsx( $zip ){
			//shared strings hold most cell text, referenced by index
			$strings = array();
			$shared  = self::load_xml( $zip, 'xl/sharedStrings.xml' );

			if( $shared ){
				foreach( $shared->getElementsByTagName( 'si' ) as $si ){
					$strings[] = $si->textContent;
				}
			}

			$sheet = self::load_xml( $zip, 'xl/worksheets/sheet1.xml' );

			if( !$sheet ){
				return '';
			}

			$rows  = '';
			$count = 0;
			$first = true;

			foreach( $sheet->getElementsByTagName( 'row' ) as $row ){
				if( $count++ > 500 ){
					break;
				}

				$cells = '';
				$tag   = $first ? 'th' : 'td';

				foreach( $row->getElementsByTagName( 'c' ) as $c ){
					$value = '';
					$v     = $c->getElementsByTagName( 'v' )->item( 0 );

					if( $v ){
						//t="s" means the value is an index into sharedStrings
						if( 's' === $c->getAttribute( 't' ) ){
							$index = (int) $v->textContent;
							$value = isset( $strings[ $index ] ) ? $strings[ $index ] : '';
						} else {
							$value = $v->textContent;
						}
					} else {
						//inline string
						$is = $c->getElementsByTagName( 'is' )->item( 0 );
						if( $is ){
							$value = $is->textContent;
						}
					}

					$cells .= '<' . $tag . '>' . esc_html( $value ) . '</' . $tag . '>';
				}

				if( '' !== $cells ){
					$rows .= '<tr>' . $cells . '</tr>';
				}

				$first = false;
			}

			return ( '' !== $rows )
				? '<div class="dl-docx dl-docx--sheet"><table class="dl-docx__table">' . $rows . '</table></div>'
				: '';
		}

		/**
		* ---------------------------------------------------------------- PPTX
		*/

		/**
		* Render each slide's text as a section.
		* @param (Object) $zip Open ZipArchive
		* @return (String) HTML
		*/
		private static function render_pptx( $zip ){
			$slides = array();

			//slide entries are not guaranteed to be in order inside the archive
			for( $i = 0; $i < $zip->numFiles; $i++ ){
				$name = $zip->getNameIndex( $i );

				if( preg_match( '#^ppt/slides/slide(\d+)\.xml$#', $name, $m ) ){
					$slides[ (int) $m[1] ] = $name;
				}
			}

			if( empty( $slides ) ){
				return '';
			}

			ksort( $slides );

			$out = '';

			foreach( $slides as $number => $entry ){
				$doc = self::load_xml( $zip, $entry );

				if( !$doc ){
					continue;
				}

				$xpath = new DOMXPath( $doc );
				$xpath->registerNamespace( 'a', 'http://schemas.openxmlformats.org/drawingml/2006/main' );

				$lines = array();

				foreach( $xpath->query( '//a:p' ) as $p ){
					$text = trim( $p->textContent );

					if( '' !== $text ){
						$lines[] = esc_html( $text );
					}
				}

				if( empty( $lines ) ){
					continue;
				}

				$out .= '<section class="dl-docx__slide">';
				$out .= '<h3 class="dl-docx__slide-number">' . sprintf(
					/* translators: %d: slide number */
					esc_html__( 'Slide %d', 'knowall-child' ),
					(int) $number
				) . '</h3>';
				$out .= '<p>' . implode( '<br />', $lines ) . '</p>';
				$out .= '</section>';
			}

			return ( '' !== $out )
				? '<div class="dl-docx dl-docx--slides">' . $out . '</div>'
				: '';
		}

	}
}
