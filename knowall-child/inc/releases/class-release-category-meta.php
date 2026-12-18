<?php
/**
* Adds Custom Link, Category Image (upload or inline SVG) and Category Access
* meta fields to the release_category taxonomy.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !function_exists( 'releases_svg_allowed_tags' ) ){
	/**
	* Allowlist of SVG elements and attributes for category icons (wp_kses format).
	* Deliberately tight: shape/path elements and presentation attributes only -
	* no script, no foreignObject, no event handlers, no href targets.
	* wp_kses matches attribute names case-insensitively, so camelCase
	* attributes like viewBox are listed lowercase and survive with their
	* original casing.
	* @return (Array) Allowed tags/attributes
	*/
	function releases_svg_allowed_tags(){
		$presentation_attrs = array(
			'id'                => true,
			'class'             => true,
			'style'             => true,
			'fill'              => true,
			'fill-rule'         => true,
			'fill-opacity'      => true,
			'stroke'            => true,
			'stroke-width'      => true,
			'stroke-linecap'    => true,
			'stroke-linejoin'   => true,
			'stroke-miterlimit' => true,
			'stroke-dasharray'  => true,
			'stroke-dashoffset' => true,
			'stroke-opacity'    => true,
			'clip-rule'         => true,
			'clip-path'         => true,
			'opacity'           => true,
			'transform'         => true,
			'color'             => true,
		);

		$allowed = array(
			'svg' => array_merge( $presentation_attrs, array(
				'xmlns'               => true,
				'viewbox'             => true,
				'width'               => true,
				'height'              => true,
				'preserveaspectratio' => true,
				'aria-hidden'         => true,
				'role'                => true,
				'focusable'           => true,
			) ),
			'g'        => $presentation_attrs,
			'defs'     => array(),
			'title'    => array(),
			'desc'     => array(),
			'path'     => array_merge( $presentation_attrs, array( 'd' => true ) ),
			'circle'   => array_merge( $presentation_attrs, array( 'cx' => true, 'cy' => true, 'r' => true ) ),
			'ellipse'  => array_merge( $presentation_attrs, array( 'cx' => true, 'cy' => true, 'rx' => true, 'ry' => true ) ),
			'rect'     => array_merge( $presentation_attrs, array( 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true, 'ry' => true ) ),
			'line'     => array_merge( $presentation_attrs, array( 'x1' => true, 'y1' => true, 'x2' => true, 'y2' => true ) ),
			'polyline' => array_merge( $presentation_attrs, array( 'points' => true ) ),
			'polygon'  => array_merge( $presentation_attrs, array( 'points' => true ) ),
			'lineargradient' => array( 'id' => true, 'x1' => true, 'y1' => true, 'x2' => true, 'y2' => true, 'gradientunits' => true, 'gradienttransform' => true ),
			'radialgradient' => array( 'id' => true, 'cx' => true, 'cy' => true, 'r' => true, 'fx' => true, 'fy' => true, 'gradientunits' => true, 'gradienttransform' => true ),
			'stop'     => array( 'offset' => true, 'stop-color' => true, 'stop-opacity' => true ),
		);

		return apply_filters( 'releases_svg_allowed_tags', $allowed );
	}
}

if( !function_exists( 'releases_svg_safe_css_properties' ) ){
	/**
	* SVG presentation CSS properties allowed in icon style attributes.
	* Icon colors are applied as inline styles (style="stroke: #hex"), but core
	* safecss_filter_attr() knows nothing about SVG styling and would strip
	* them - leaving stroke-based icons invisible.
	* @return (Array) CSS property names
	*/
	function releases_svg_safe_css_properties(){
		$properties = array(
			'fill',
			'fill-opacity',
			'fill-rule',
			'stroke',
			'stroke-width',
			'stroke-linecap',
			'stroke-linejoin',
			'stroke-miterlimit',
			'stroke-dasharray',
			'stroke-dashoffset',
			'stroke-opacity',
			'stop-color',
			'stop-opacity',
			'clip-rule',
		);

		return apply_filters( 'releases_svg_safe_css_properties', $properties );
	}
}

if( !function_exists( 'releases_svg_safe_style_css_filter' ) ){
	/**
	* safe_style_css callback: adds the SVG presentation properties to the
	* allowed inline CSS list. Only hooked while releases_sanitize_svg_icon runs.
	* @param (Array) $properties Allowed CSS property names
	* @return (Array) Allowed CSS property names plus SVG presentation properties
	*/
	function releases_svg_safe_style_css_filter( $properties ){
		return array_merge( (array) $properties, releases_svg_safe_css_properties() );
	}
}

if( !function_exists( 'releases_svg_allow_css_color_functions' ) ){
	/**
	* safecss_filter_attr_allow_css callback: browsers serialize inline icon
	* colors as rgb()/rgba()/hsl()/hsla(), which core rejects outright because
	* of the parentheses. Allow them only on the SVG presentation properties
	* and only when the value is a single plain color function (digits, dots,
	* commas, percent, slash - no nested functions, urls or expressions).
	* Only hooked while releases_sanitize_svg_icon runs.
	* @param (Bool) $allow_css Core's verdict on the declaration
	* @param (String) $css_test_string The declaration under test, e.g. stroke: rgb(1, 2, 3)
	* @return (Bool) Whether to allow the declaration
	*/
	function releases_svg_allow_css_color_functions( $allow_css, $css_test_string ){
		if( $allow_css ){
			return $allow_css;
		}

		$parts = explode( ':', (string) $css_test_string, 2 );
		if( 2 !== count( $parts ) ){
			return $allow_css;
		}

		$property = strtolower( trim( $parts[0] ) );
		$value    = strtolower( trim( $parts[1] ) );

		if( !in_array( $property, releases_svg_safe_css_properties(), true ) ){
			return $allow_css;
		}

		if( preg_match( '/^(rgb|rgba|hsl|hsla)\(\s*[\d.,%\s\/]+\)$/', $value ) ){
			return true;
		}

		return $allow_css;
	}
}

if( !function_exists( 'releases_sanitize_svg_icon' ) ){
	/**
	* Sanitize an inline SVG category icon against the allowlist.
	* Applied when the icon is SAVED - never at render time, so stored icons
	* are untouched until edited.
	* @param (String) $svg Raw (unslashed) SVG markup
	* @return (String) Sanitized SVG markup, or empty string when nothing safe remains
	*/
	function releases_sanitize_svg_icon( $svg ){
		if( !is_string( $svg ) || '' === trim( $svg ) ){
			return '';
		}

		//icon colors live in inline styles - extend core's CSS filtering to
		//understand SVG presentation properties for the duration of this call only
		add_filter( 'safe_style_css', 'releases_svg_safe_style_css_filter' );
		add_filter( 'safecss_filter_attr_allow_css', 'releases_svg_allow_css_color_functions', 10, 2 );

		$clean = wp_kses( $svg, releases_svg_allowed_tags() );

		remove_filter( 'safe_style_css', 'releases_svg_safe_style_css_filter' );
		remove_filter( 'safecss_filter_attr_allow_css', 'releases_svg_allow_css_color_functions' );

		//if the svg element itself was rejected there is no usable icon left
		if( false === stripos( $clean, '<svg' ) ){
			return '';
		}

		return $clean;
	}
}

if( !function_exists( 'releases_get_access_levels' ) ){
	/**
	* The Category Access levels, keyed by stored meta value.
	* @return (Array) level key => human label
	*/
	function releases_get_access_levels(){
		$levels = array(
			'public'    => __( 'Public', 'knowall-child' ),
			'logged_in' => __( 'Logged In Users', 'knowall-child' ),
			'admin'     => __( 'Administrators Only', 'knowall-child' ),
		);

		return apply_filters( 'releases_access_levels', $levels );
	}
}

if( !function_exists( 'releases_get_category_access' ) ){
	/**
	* Get the access level for a release category, falling back to public.
	* @param (Int) $term_id The term ID
	* @return (String) A valid access level key
	*/
	function releases_get_category_access( $term_id ){
		$access = get_term_meta( $term_id, 'restrict_access', true );

		if( !array_key_exists( $access, releases_get_access_levels() ) ){
			return 'public';
		}

		return $access;
	}
}

if( !function_exists( 'releases_get_category_custom_link' ) ){
	/**
	* Get the custom link override for a release category.
	* @param (Int) $term_id The term ID
	* @return (String) The custom link, or empty string
	*/
	function releases_get_category_custom_link( $term_id ){
		return (string) get_term_meta( $term_id, 'custom_link', true );
	}
}

if( !function_exists( 'releases_get_category_svg' ) ){
	/**
	* Get the inline SVG icon for a release category, colour applied.
	* @param (Int) $term_id The term ID
	* @return (String) SVG markup, or empty string
	*/
	function releases_get_category_svg( $term_id ){
		$svg = get_term_meta( $term_id, 'meta_svg', true );

		if( empty( $svg ) ){
			return '';
		}

		return stripslashes( $svg );
	}
}

if( !function_exists( 'releases_get_category_image_id' ) ){
	/**
	* Get the uploaded image attachment ID for a release category.
	* @param (Int) $term_id The term ID
	* @return (Int) Attachment ID, or 0
	*/
	function releases_get_category_image_id( $term_id ){
		return absint( get_term_meta( $term_id, 'meta_image', true ) );
	}
}

if( !class_exists( 'Release_Category_Meta' ) ){
	class Release_Category_Meta {

		/**
		* The taxonomy these fields belong to.
		*
		* Passed in rather than fixed, so the same field set serves every
		* section taxonomy - Releases, Common Workflows and any added later -
		* without duplicating the form, the save handler or the sanitising.
		*
		* @var (String)
		*/
		private $taxonomy;

		//kept for backwards compatibility with anything reading it statically
		const TAXONOMY = 'release_category';

		//nonce action and field name for the term meta save
		const NONCE_ACTION = 'releases_save_category_meta';
		const NONCE_NAME   = 'releases_category_meta_nonce';

		//default icon colour, matching the picker default
		const DEFAULT_SVG_COLOR = '#2563eb';

		/**
		* @param (String) $taxonomy The taxonomy to attach the fields to
		*/
		function __construct( $taxonomy = self::TAXONOMY ){
			$this->taxonomy = (string) $taxonomy;

			//add and edit form fields
			add_action( $this->taxonomy . '_add_form_fields', array( $this, 'render_add_fields' ), 10, 2 );
			add_action( $this->taxonomy . '_edit_form_fields', array( $this, 'render_edit_fields' ), 10, 2 );

			//save
			add_action( 'created_' . $this->taxonomy, array( $this, 'save_meta' ), 10, 2 );
			add_action( 'edited_' . $this->taxonomy, array( $this, 'save_meta' ), 10, 2 );

			//image preview column in the categories list table
			add_filter( 'manage_edit-' . $this->taxonomy . '_columns', array( $this, 'add_image_column' ) );
			add_filter( 'manage_' . $this->taxonomy . '_custom_column', array( $this, 'render_image_column' ), 10, 3 );

			//scripts and styles for the media picker and colour picker
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts_and_styles' ) );

			//term link filter so the custom_link override actually takes effect
			add_filter( 'term_link', array( $this, 'filter_term_link' ), 10, 3 );
		}

		/**
		* Render the meta fields on the Add New Release Category screen
		*/
		function render_add_fields(){
			wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );
			$default_preview = get_stylesheet_directory_uri() . '/assets/img/no-image.png';
			?>
			<div class="form-field">
				<label for="release-custom-link"><?php esc_html_e( 'Custom Link', 'knowall-child' ); ?></label>
				<input type="text" name="term_meta[custom_link]" id="release-custom-link" value="" />
				<p><?php esc_html_e( 'Set a custom link to override the category archive display (default: leave blank for category archive)', 'knowall-child' ); ?></p>
			</div>

			<div class="form-field">
				<label for="release-meta-image"><?php esc_html_e( 'Category Image', 'knowall-child' ); ?></label>
				<img src="<?php echo esc_url( $default_preview ); ?>" id="release-meta-image-preview" class="release-meta-image-preview" alt="" />
				<div id="release-svg-preview" class="release-svg-preview"></div>
				<br />
				<input type="hidden" name="term_meta[meta_image]" id="release-meta-image" value="" />
				<input type="hidden" name="term_meta[meta_svg]" id="release-meta-svg" value="" />
				<input type="button" id="release-meta-image-button" class="button" value="<?php esc_attr_e( 'Choose or Upload an Image', 'knowall-child' ); ?>" />
				<input type="button" id="release-meta-image-remove" class="button" value="<?php esc_attr_e( 'Remove Image', 'knowall-child' ); ?>" />
				<p><?php esc_html_e( 'This will be displayed in various places in the Releases archive', 'knowall-child' ); ?></p>
			</div>

			<div class="form-field">
				<label for="release-meta-svg-color"><?php esc_html_e( 'Icon Colour', 'knowall-child' ); ?></label>
				<input type="text" name="term_meta[meta_svg_color]" id="release-meta-svg-color" class="release-meta-color" value="<?php echo esc_attr( self::DEFAULT_SVG_COLOR ); ?>" />
				<p><?php esc_html_e( 'Applied to an inline SVG icon. Has no effect on an uploaded image.', 'knowall-child' ); ?></p>
			</div>

			<div class="form-field">
				<label for="release-restrict-access"><?php esc_html_e( 'Category Access', 'knowall-child' ); ?></label>
				<select name="term_meta[restrict_access]" id="release-restrict-access">
					<?php foreach( releases_get_access_levels() as $level_key => $level_label ): ?>
						<option value="<?php echo esc_attr( $level_key ); ?>"><?php echo esc_html( $level_label ); ?></option>
					<?php endforeach; ?>
				</select>
				<p><?php esc_html_e( 'Set who can view this release category and the releases inside it', 'knowall-child' ); ?></p>
			</div>
			<?php
		}

		/**
		* Render the meta fields on the Edit Release Category screen
		* @param (Object) $term The WordPress term
		*/
		function render_edit_fields( $term ){
			wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );

			$t_id = $term->term_id;

			$default_preview = get_stylesheet_directory_uri() . '/assets/img/no-image.png';

			$meta_image       = releases_get_category_image_id( $t_id );
			$attachment_thumb = ( !empty( $meta_image ) ) ? wp_get_attachment_image_src( $meta_image, 'thumbnail' ) : null;
			$thumbnail_url    = ( !empty( $attachment_thumb ) ) ? $attachment_thumb[0] : $default_preview;

			$meta_svg       = releases_get_category_svg( $t_id );
			$meta_svg_color = get_term_meta( $t_id, 'meta_svg_color', true );
			$meta_svg_color = ( !empty( $meta_svg_color ) ) ? $meta_svg_color : self::DEFAULT_SVG_COLOR;
			$custom_link    = releases_get_category_custom_link( $t_id );
			$access         = releases_get_category_access( $t_id );
			?>
			<tr class="form-field">
				<th scope="row" valign="top"><label for="release-custom-link"><?php esc_html_e( 'Custom Link', 'knowall-child' ); ?></label></th>
				<td>
					<p>
						<input type="text" name="term_meta[custom_link]" id="release-custom-link" class="regular-text" value="<?php echo esc_attr( $custom_link ); ?>" />
					</p>
					<p class="description"><?php esc_html_e( 'Set a custom link to override the category archive display (default: leave blank for category archive)', 'knowall-child' ); ?></p>
				</td>
			</tr>

			<tr class="form-field">
				<th scope="row" valign="top"><label for="release-meta-image"><?php esc_html_e( 'Category Image', 'knowall-child' ); ?></label></th>
				<td>
					<img src="<?php echo esc_url( $thumbnail_url ); ?>" id="release-meta-image-preview" class="release-meta-image-preview" alt="" />
					<div id="release-svg-preview" class="release-svg-preview"><?php echo wp_kses( $meta_svg, releases_svg_allowed_tags() ); ?></div>
					<br />
					<input type="hidden" name="term_meta[meta_image]" id="release-meta-image" value="<?php echo esc_attr( $meta_image ); ?>" />
					<input type="hidden" name="term_meta[meta_svg]" id="release-meta-svg" value="<?php echo esc_attr( $meta_svg ); ?>" />
					<input type="button" id="release-meta-image-button" class="button" value="<?php esc_attr_e( 'Choose or Upload an Image', 'knowall-child' ); ?>" />
					<input type="button" id="release-meta-image-remove" class="button" value="<?php esc_attr_e( 'Remove Image', 'knowall-child' ); ?>" />
					<p class="description"><?php esc_html_e( 'This will be displayed in various places in the Releases archive', 'knowall-child' ); ?></p>
				</td>
			</tr>

			<tr class="form-field">
				<th scope="row" valign="top"><label for="release-meta-svg-color"><?php esc_html_e( 'Icon Colour', 'knowall-child' ); ?></label></th>
				<td>
					<p>
						<input type="text" name="term_meta[meta_svg_color]" id="release-meta-svg-color" class="release-meta-color" value="<?php echo esc_attr( $meta_svg_color ); ?>" />
					</p>
					<p class="description"><?php esc_html_e( 'Applied to an inline SVG icon. Has no effect on an uploaded image.', 'knowall-child' ); ?></p>
				</td>
			</tr>

			<tr class="form-field">
				<th scope="row" valign="top"><label for="release-restrict-access"><?php esc_html_e( 'Category Access', 'knowall-child' ); ?></label></th>
				<td>
					<select name="term_meta[restrict_access]" id="release-restrict-access">
						<?php foreach( releases_get_access_levels() as $level_key => $level_label ): ?>
							<option value="<?php echo esc_attr( $level_key ); ?>" <?php selected( $access, $level_key ); ?>>
								<?php echo esc_html( $level_label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Set who can view this release category and the releases inside it', 'knowall-child' ); ?></p>
				</td>
			</tr>
			<?php
		}

		/**
		* Enqueue the media picker, colour picker and styles on the release
		* category screen only.
		*/
		function enqueue_scripts_and_styles(){
			$screen = get_current_screen();

			if( !$screen || !is_a( $screen, 'WP_Screen' ) || 'edit-' . $this->taxonomy !== $screen->id ){
				return;
			}

			$theme_uri     = get_stylesheet_directory_uri();
			$theme_dir     = get_stylesheet_directory();
			$style_path    = '/assets/css/release-category-meta.css';
			$script_path   = '/assets/js/release-category-meta.js';
			$style_version = file_exists( $theme_dir . $style_path ) ? filemtime( $theme_dir . $style_path ) : false;
			$script_version = file_exists( $theme_dir . $script_path ) ? filemtime( $theme_dir . $script_path ) : false;

			wp_enqueue_media();
			wp_enqueue_style( 'wp-color-picker' );

			wp_enqueue_style( 'release-category-meta', $theme_uri . $style_path, array( 'wp-color-picker' ), $style_version );

			wp_enqueue_script( 'release-category-meta', $theme_uri . $script_path, array( 'jquery', 'wp-color-picker' ), $script_version, true );

			wp_localize_script( 'release-category-meta', 'releaseCategoryMeta', array(
				'title'    => __( 'Choose or Upload an Image', 'knowall-child' ),
				'button'   => __( 'Use this image', 'knowall-child' ),
				'noImage'  => $theme_uri . '/assets/img/no-image.png',
			) );
		}

		/**
		* Save the release category meta.
		* Verifies the nonce and capability, then sanitizes each field
		* individually rather than trusting the posted array.
		* @param (Int) $term_id The term ID
		*/
		function save_meta( $term_id ){
			//nonce - the term screens post to edit-tags.php / term.php
			if( !isset( $_POST[ self::NONCE_NAME ] ) || !wp_verify_nonce( sanitize_key( $_POST[ self::NONCE_NAME ] ), self::NONCE_ACTION ) ){
				return;
			}

			//capability - matches the taxonomy's edit_terms capability
			if( !current_user_can( 'manage_categories' ) ){
				return;
			}

			if( !isset( $_POST['term_meta'] ) || !is_array( $_POST['term_meta'] ) ){
				return;
			}

			$posted = wp_unslash( $_POST['term_meta'] );

			//custom_link - stored empty rather than deleted, so the field round-trips
			if( isset( $posted['custom_link'] ) ){
				$custom_link = esc_url_raw( trim( (string) $posted['custom_link'] ) );
				update_term_meta( $term_id, 'custom_link', $custom_link );
			}

			//meta_image - attachment ID only
			if( isset( $posted['meta_image'] ) ){
				$meta_image = absint( $posted['meta_image'] );
				update_term_meta( $term_id, 'meta_image', $meta_image );
			}

			//meta_svg - sanitized against the icon allowlist at save time
			if( isset( $posted['meta_svg'] ) ){
				$meta_svg = releases_sanitize_svg_icon( (string) $posted['meta_svg'] );
				update_term_meta( $term_id, 'meta_svg', wp_slash( $meta_svg ) );
			}

			//meta_svg_color - hex colour only
			if( isset( $posted['meta_svg_color'] ) ){
				$meta_svg_color = sanitize_hex_color( (string) $posted['meta_svg_color'] );
				$meta_svg_color = ( !empty( $meta_svg_color ) ) ? $meta_svg_color : self::DEFAULT_SVG_COLOR;
				update_term_meta( $term_id, 'meta_svg_color', $meta_svg_color );
			}

			//restrict_access - must be one of the registered levels
			if( isset( $posted['restrict_access'] ) ){
				$access = sanitize_key( $posted['restrict_access'] );
				if( !array_key_exists( $access, releases_get_access_levels() ) ){
					$access = 'public';
				}
				update_term_meta( $term_id, 'restrict_access', $access );
			}
		}

		/**
		* Register an image preview column in the categories list table,
		* inserted before Name so a category's visual identity is visible at a glance.
		* @param (Array) $columns Existing columns
		* @return (Array) Columns with the image column inserted before Name
		*/
		function add_image_column( $columns ){
			$new_columns = array();
			foreach( $columns as $key => $label ){
				if( 'name' === $key ){
					$new_columns['release_category_image'] = __( 'Image', 'knowall-child' );
				}
				$new_columns[ $key ] = $label;
			}
			return $new_columns;
		}

		/**
		* Render the category image preview cell.
		* @param (String) $content Existing cell content
		* @param (String) $column_name Column slug
		* @param (Int) $term_id Term ID
		* @return (String) Cell content
		*/
		function render_image_column( $content, $column_name, $term_id ){
			if( 'release_category_image' !== $column_name ){
				return $content;
			}

			//inline SVG icon takes precedence, matching the term edit screen
			$svg = releases_get_category_svg( $term_id );
			if( !empty( $svg ) ){
				return '<span class="release-cat-thumb release-cat-thumb--svg">' . wp_kses( $svg, releases_svg_allowed_tags() ) . '</span>';
			}

			//uploaded image
			$att_id = releases_get_category_image_id( $term_id );
			if( !empty( $att_id ) ){
				$img = wp_get_attachment_image( $att_id, 'thumbnail', false, array( 'class' => 'release-cat-thumb__img', 'alt' => '' ) );
				if( $img ){
					return '<span class="release-cat-thumb release-cat-thumb--img">' . $img . '</span>';
				}
			}

			//quiet placeholder so it is obvious which categories still need an image
			return '<span class="release-cat-thumb release-cat-thumb--empty" aria-hidden="true"></span>';
		}

		/**
		* Filter term_link to return the custom_link for the category if set
		* @param (String) $termlink The term link to be filtered
		* @param (Object) $term The term object
		* @param (String) $taxonomy The taxonomy
		* @return (String) The filtered termlink
		*/
		function filter_term_link( $termlink, $term, $taxonomy ){
			if( empty( $taxonomy ) || $this->taxonomy !== $taxonomy ){
				return $termlink;
			}

			$custom_link = releases_get_category_custom_link( $term->term_id );

			if( !empty( $custom_link ) ){
				$termlink = $custom_link;
			}

			return $termlink;
		}

	} //end class
} //end class exists
