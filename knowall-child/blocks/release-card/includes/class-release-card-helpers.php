<?php
/**
* Release_Card_Helpers
*
* Data resolution and CSS value sanitizing for the Release Category Card block.
* Kept separate from the renderer so category lookups and style handling are
* testable and reusable by any future release blocks.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'Release_Card_Helpers' ) ){

	class Release_Card_Helpers {

		//the default section taxonomy, used when a block does not name one
		const TAXONOMY  = 'release_category';

		//section terms live on knowledge base articles
		const POST_TYPE = 'ht_kb';

		/**
		* The taxonomy the current render is working with.
		*
		* Held statically rather than threaded through every method signature: these
		* helpers are all static and call each other several levels deep, so passing
		* a taxonomy down would touch a dozen signatures for no gain. The renderer
		* sets it once per block, and it is reset afterwards.
		*
		* @var (String|Null)
		*/
		private static $current_taxonomy = null;

		/**
		* Point the helpers at a taxonomy for the duration of one block render.
		*
		* @param (String) $taxonomy Taxonomy name, or empty to restore the default
		* @return (Void)
		*/
		public static function set_taxonomy( $taxonomy ){
			$taxonomy = (string) $taxonomy;

			self::$current_taxonomy = ( '' !== $taxonomy && taxonomy_exists( $taxonomy ) ) ? $taxonomy : null;
		}

		/**
		* The taxonomy in use for this render.
		* @return (String) Taxonomy name
		*/
		public static function taxonomy(){
			return self::$current_taxonomy ? self::$current_taxonomy : self::TAXONOMY;
		}

		/**
		* Get all top-level release categories as resolved card arrays.
		* @return (Array) List of resolved category arrays
		*/
		public static function get_all_categories(){
			$terms = get_terms( array(
				'taxonomy'   => self::taxonomy(),
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			) );

			if( is_wp_error( $terms ) || empty( $terms ) ){
				return array();
			}

			$categories = array();
			foreach( $terms as $term ){
				$categories[] = self::get_category_data( $term->term_id );
			}

			return array_filter( $categories );
		}

		/**
		* Resolve a single term into the array shape the renderer consumes.
		* All display data is read fresh here, so saved blocks never hold stale
		* names, descriptions or counts.
		* @param (Int) $term_id The term ID
		* @param (Bool) $enabled Whether the entry is enabled in the block
		* @return (Array|null) Resolved category data, or null when the term is gone
		*/
		public static function get_category_data( $term_id, $enabled = true ){
			$term = get_term( (int) $term_id, self::taxonomy() );

			if( !$term || is_wp_error( $term ) ){
				return null;
			}

			//custom_link overrides the archive URL, matching the term meta field
			$custom_link = function_exists( 'releases_get_category_custom_link' ) ? releases_get_category_custom_link( $term->term_id ) : '';

			return array(
				'id'          => (int) $term->term_id,
				'term_id'     => (int) $term->term_id,
				'name'        => $term->name,
				'slug'        => $term->slug,
				'description' => $term->description,
				'count'       => (int) $term->count,
				'parent'      => (int) $term->parent,
				'link'        => get_term_link( $term ),
				'custom_link' => $custom_link,
				'enabled'     => (bool) $enabled,
				'thumbnail'   => self::get_category_thumbnail( $term->term_id ),
			);
		}

		/**
		* Build the category icon markup - inline SVG takes precedence over an
		* uploaded image, matching the term edit screen and the list table column.
		* @param (Int) $term_id The term ID
		* @return (String) Icon markup, or empty string
		*/
		public static function get_category_thumbnail( $term_id ){
			//inline SVG icon, with its saved colour applied
			if( function_exists( 'releases_get_category_svg' ) ){
				$svg = releases_get_category_svg( $term_id );

				if( !empty( $svg ) ){
					$color = get_term_meta( $term_id, 'meta_svg_color', true );
					$color = sanitize_hex_color( $color );

					$allowed = function_exists( 'releases_svg_allowed_tags' ) ? releases_svg_allowed_tags() : array();
					$svg     = wp_kses( $svg, $allowed );

					if( !empty( $color ) && !empty( $svg ) ){
						//only add a stroke when the markup does not already carry one
						if( false === stripos( $svg, 'stroke' ) ){
							$svg = preg_replace( '/<svg\b/i', '<svg style="stroke: ' . esc_attr( $color ) . ';"', $svg, 1 );
						}
					}

					return $svg;
				}
			}

			//uploaded image
			if( function_exists( 'releases_get_category_image_id' ) ){
				$att_id = releases_get_category_image_id( $term_id );

				if( !empty( $att_id ) ){
					return wp_get_attachment_image( $att_id, 'thumbnail', false, array(
						'class' => 'release-categories-list__item-icon-img',
						'alt'   => '',
					) );
				}
			}

			return '';
		}

		/**
		* Whether a resolved category is enabled for display in the block.
		* @param (Array) $category Resolved category array
		* @return (Bool) True when enabled
		*/
		public static function is_category_enabled( $category ){
			if( !isset( $category['enabled'] ) ){
				return true;
			}

			return (bool) $category['enabled'];
		}

		/**
		* The site-wide default field to sort releases by.
		*
		* The Heroic KB block reads this from the plugin's own settings screen
		* (hkb_archive_sortby). Releases has no settings page, so the default
		* lives here and is overridable per site with the
		* releases_archive_sortby filter, e.g.
		* add_filter( 'releases_archive_sortby', fn() => 'title' );
		*
		* @return (String) An orderby value accepted by get_releases_for_terms
		*/
		public static function get_global_sortby(){
			$sortby = get_option( 'releases_archive_sortby', 'date' );

			$sortby = apply_filters( 'releases_archive_sortby', $sortby );

			if( !in_array( $sortby, array( 'date', 'modified', 'title', 'menu_order' ), true ) ){
				$sortby = 'date';
			}

			return $sortby;
		}

		/**
		* The site-wide default sort direction for releases.
		* Overridable with the releases_archive_sortorder filter.
		* @return (String) Either asc or desc
		*/
		public static function get_global_sortorder(){
			$sortorder = get_option( 'releases_archive_sortorder', 'desc' );

			$sortorder = apply_filters( 'releases_archive_sortorder', $sortorder );

			return ( 'asc' === strtolower( (string) $sortorder ) ) ? 'asc' : 'desc';
		}

		/**
		* Fetch releases for many terms in a single query, so a grid of cards
		* costs one query instead of one per card.
		* @param (Array) $term_ids Term IDs to fetch releases for
		* @param (Int) $limit Max releases per term
		* @param (String) $sort_by Order by: date, title or menu_order
		* @param (String) $sort_order ASC or DESC
		* @return (Array) term_id => WP_Post[] map
		*/
		public static function get_releases_for_terms( $term_ids, $limit = 5, $sort_by = 'date', $sort_order = 'desc' ){
			$term_ids = array_filter( array_map( 'absint', (array) $term_ids ) );

			if( empty( $term_ids ) || $limit < 1 ){
				return array();
			}

			$orderby = in_array( $sort_by, array( 'date', 'title', 'menu_order', 'modified' ), true ) ? $sort_by : 'date';
			$order   = ( 'asc' === strtolower( $sort_order ) ) ? 'ASC' : 'DESC';

			/**
			* One query for every term, then bucketed in PHP. Over-fetching is
			* bounded by term count x limit, which stays small for a card grid,
			* and beats issuing a query per card.
			*/
			$query = new WP_Query( array(
				'post_type'              => self::POST_TYPE,
				'post_status'            => 'publish',
				'posts_per_page'         => count( $term_ids ) * $limit,
				'orderby'                => $orderby,
				'order'                  => $order,
				'ignore_sticky_posts'    => true,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'tax_query'              => array(
					array(
						'taxonomy' => self::taxonomy(),
						'field'    => 'term_id',
						'terms'    => $term_ids,
					),
				),
			) );

			$buckets = array();
			foreach( $term_ids as $term_id ){
				$buckets[ $term_id ] = array();
			}

			foreach( $query->posts as $post ){
				$post_terms = wp_get_post_terms( $post->ID, self::taxonomy(), array( 'fields' => 'ids' ) );

				if( is_wp_error( $post_terms ) ){
					continue;
				}

				foreach( $post_terms as $post_term_id ){
					if( isset( $buckets[ $post_term_id ] ) && count( $buckets[ $post_term_id ] ) < $limit ){
						$buckets[ $post_term_id ][] = $post;
					}
				}
			}

			return $buckets;
		}

		/**
		* Whether we are on a release category archive.
		* @return (Bool) True on a release_category archive
		*/
		public static function is_category_page(){
			return is_tax( self::taxonomy() );
		}

		/**
		* Get the child categories of a term as resolved card arrays.
		* @param (Object) $term The parent term
		* @return (Array) Resolved subcategory arrays
		*/
		public static function get_sub_categories( $term ){
			if( !$term || !isset( $term->term_id ) ){
				return array();
			}

			$children = get_terms( array(
				'taxonomy'   => self::taxonomy(),
				'hide_empty' => false,
				'parent'     => (int) $term->term_id,
				'orderby'    => 'name',
				'order'      => 'ASC',
			) );

			if( is_wp_error( $children ) || empty( $children ) ){
				return array();
			}

			$sub_categories = array();
			foreach( $children as $child ){
				$sub_categories[] = self::get_category_data( $child->term_id );
			}

			return array_filter( $sub_categories );
		}

		/**
		* Whether a category is viewable by the current user, honouring the
		* Category Access term meta.
		* @param (Array) $category Resolved category array
		* @return (Bool) True when visible
		*/
		public static function is_category_visible_to_current_user( $category ){
			$term_id = isset( $category['term_id'] ) ? (int) $category['term_id'] : 0;

			if( !$term_id || !function_exists( 'releases_get_category_access' ) ){
				return true;
			}

			//editors and above always see everything
			if( current_user_can( 'edit_others_posts' ) ){
				return true;
			}

			$level = releases_get_category_access( $term_id );

			switch( $level ){
				case 'admin':
					return current_user_can( 'manage_options' ) || ( class_exists( 'SSO_Roles' ) && SSO_Roles::current_user_is_training_admin() );

				case 'logged_in':
					return is_user_logged_in();
			}

			return true;
		}

		/**
		* Render the article count badge for a release category.
		* @param (Int) $count The number of articles in the release
		* @return (String) Count markup
		*/
		public static function generate_release_count_markup( $count ){
			$count = (int) $count;

			/**
			* "articles", not "releases": what a release category contains is
			* knowledge base articles tagged into that release, so counting them as
			* releases read as though the category held nine separate releases.
			*/
			$label = sprintf(
				/* translators: %s: number of articles */
				_n( '%s article', '%s articles', $count, 'knowall-child' ),
				number_format_i18n( $count )
			);

			return '<span class="release-categories-list__item-count">' . esc_html( $label ) . '</span>';
		}

		/**
		* Resolve a WordPress preset style value to usable CSS.
		* Turns var:preset|color|primary into var(--wp--preset--color--primary).
		* @param (Mixed) $value The stored style value
		* @return (String) CSS-ready value
		*/
		public static function get_transformed_style_variable_value( $value ){
			if( !is_string( $value ) ){
				return '';
			}

			if( 0 === strpos( $value, 'var:preset|' ) ){
				$parts = explode( '|', $value );

				if( 3 === count( $parts ) ){
					return 'var(--wp--preset--' . $parts[1] . '--' . $parts[2] . ')';
				}
			}

			return $value;
		}

		/**
		* Sanitize a CSS colour value. Accepts hex, rgb/rgba, hsl/hsla, named
		* colours and CSS custom properties; rejects anything else so a value
		* cannot break out of the declaration it sits in.
		* @param (String) $color The colour value
		* @return (String) The colour, or empty string when not recognized
		*/
		public static function sanitize_css_color( $color ){
			if( !is_string( $color ) || '' === trim( $color ) ){
				return '';
			}

			$color = trim( $color );

			//a stray ; or } would inject rules when interpolated into a stylesheet
			if( preg_match( '/[;{}<>]/', $color ) ){
				return '';
			}

			//hex
			if( preg_match( '/^#([a-f0-9]{3}|[a-f0-9]{4}|[a-f0-9]{6}|[a-f0-9]{8})$/i', $color ) ){
				return $color;
			}

			//rgb/rgba/hsl/hsla, digits and separators only
			if( preg_match( '/^(rgb|rgba|hsl|hsla)\(\s*[\d.,%\s\/]+\)$/i', $color ) ){
				return $color;
			}

			//css custom property, optionally with a simple fallback
			if( preg_match( '/^var\(\s*--[a-z0-9-]+\s*(,\s*[#a-z0-9.,%\s()-]+)?\)$/i', $color ) ){
				return $color;
			}

			//named colour keyword
			if( preg_match( '/^[a-z]+$/i', $color ) ){
				return $color;
			}

			return '';
		}

		/**
		* Build a background declaration from a preset slug or a raw value.
		* @param (String) $value Preset slug or CSS value
		* @param (String) $type Either color or gradient
		* @return (String) CSS declaration, or empty string
		*/
		public static function generate_background_style( $value, $type = 'color' ){
			if( empty( $value ) || !is_string( $value ) ){
				return '';
			}

			//preset slugs arrive as plain slugs, e.g. "primary" or "vivid-cyan-blue"
			if( preg_match( '/^[a-z0-9-]+$/i', $value ) ){
				if( 'gradient' === $type ){
					return 'background: var(--wp--preset--gradient--' . sanitize_html_class( $value ) . ');';
				}

				return 'background-color: var(--wp--preset--color--' . sanitize_html_class( $value ) . ');';
			}

			if( 'gradient' === $type ){
				$safe = safecss_filter_attr( 'background: ' . $value );
				return ( '' !== $safe ) ? $safe . ';' : '';
			}

			$safe = self::sanitize_css_color( $value );
			return ( '' !== $safe ) ? 'background-color: ' . $safe . ';' : '';
		}

		/**
		* Sanitize a CSS length/size value (padding, gap, border width).
		* @param (Mixed) $value The value to sanitize
		* @return (String) The value, or empty string when not recognized
		*/
		public static function sanitize_css_length( $value ){
			if( !is_string( $value ) || '' === trim( $value ) ){
				return '';
			}

			$value = self::get_transformed_style_variable_value( trim( $value ) );

			if( preg_match( '/[;{}<>]/', $value ) ){
				return '';
			}

			//numbers with units, calc/clamp/min/max, var(), or bare 0
			if( preg_match( '/^(0|[\d.]+(px|em|rem|%|vh|vw|ch|ex|pt|cm|mm|in|pc)?)$/i', $value ) ){
				return $value;
			}

			if( preg_match( '/^(var|calc|clamp|min|max)\([^;{}<>]*\)$/i', $value ) ){
				return $value;
			}

			return '';
		}

	}
}
