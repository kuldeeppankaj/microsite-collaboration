<?php
/**
* Release_Card_Renderer
*
* Renders the Release Category Card block on the frontend and in the editor
* preview (via ServerSideRender). Structured after the Heroic KB category card
* renderer so the pipeline is readable in stages:
*
*   - __construct()           normalizes attributes
*   - get_card_data()         resolves fresh category data and style strings
*   - render()                assembles the full block markup
*   - render_card()           one category card
*   - render_release_list()   the release list + View all fragment
*   - render_card_body()      shared icon / title / count / description body
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'Release_Card_Renderer' ) ){

	class Release_Card_Renderer {

		//normalized attribute values
		private $categories;
		private $category_columns;
		private $category_align;
		private $card_type;
		private $show_category_icon;
		private $category_icon_position;
		private $show_category_name;
		private $show_category_description;
		private $show_category_posts_count;
		private $posts_count_position;
		private $show_article_list;
		private $num_articles;
		private $show_view_all_link;
		private $use_global_sorting;
		private $article_sort_by;
		private $article_sort_order;
		private $background_color;
		private $gradient;
		private $border_color;
		private $style;
		private $block_id;
		private $saved_category_entries;
		private $ignore_category_context;
		private $heading_tag;

		//resolved render data
		private $card_data = null;
		private $sub_categories = null;

		/**
		* @param (Array) $attributes Raw block attributes as passed by WordPress
		*/
		public function __construct( array $attributes ){
			/**
			* Which section this block belongs to.
			*
			* Set before anything else, because the helpers read it while resolving
			* terms - so a block placed on the Common Workflows page lists workflow
			* categories, and the same block on the Releases page lists releases.
			*
			* Blocks saved before this attribute existed have no value, and fall back
			* to release_category - which is what they were.
			*/
			Release_Card_Helpers::set_taxonomy(
				isset( $attributes['taxonomy'] ) ? (string) $attributes['taxonomy'] : Release_Card_Helpers::TAXONOMY
			);

			$this->categories                = ( isset( $attributes['categories'] ) && is_array( $attributes['categories'] ) ) ? $attributes['categories'] : array();
			$this->category_columns          = isset( $attributes['categoryColumns'] ) ? (int) $attributes['categoryColumns'] : 2;
			$this->category_align            = isset( $attributes['categoryAlign'] ) ? sanitize_html_class( $attributes['categoryAlign'], 'left' ) : 'left';
			$this->card_type                 = isset( $attributes['cardType'] ) ? sanitize_html_class( $attributes['cardType'], 'simple' ) : 'simple';
			$this->show_category_icon        = isset( $attributes['showCategoryIcon'] ) ? (bool) $attributes['showCategoryIcon'] : false;
			$this->show_category_name        = isset( $attributes['showCategoryName'] ) ? (bool) $attributes['showCategoryName'] : true;
			$this->show_category_description = isset( $attributes['showCategoryDescription'] ) ? (bool) $attributes['showCategoryDescription'] : true;
			$this->show_category_posts_count = isset( $attributes['showCategoryPostsCount'] ) ? (bool) $attributes['showCategoryPostsCount'] : false;
			$this->posts_count_position      = isset( $attributes['postsCountPosition'] ) ? sanitize_html_class( $attributes['postsCountPosition'], 'after-title' ) : 'after-title';
			$this->show_article_list         = isset( $attributes['showArticleList'] ) ? (bool) $attributes['showArticleList'] : false;
			$this->num_articles              = isset( $attributes['numArticles'] ) ? (int) $attributes['numArticles'] : 5;
			$this->show_view_all_link        = isset( $attributes['showViewAllLink'] ) ? (bool) $attributes['showViewAllLink'] : true;
			$this->use_global_sorting        = isset( $attributes['useGlobalSorting'] ) ? (bool) $attributes['useGlobalSorting'] : true;

			/**
			* On a category archive the block normally switches to showing that
			* category plus its subcategories. A sidebar navigation instance wants
			* the full category list regardless of what page it sits on, so it can
			* opt out of that context switch.
			*/
			$this->ignore_category_context   = isset( $attributes['ignoreCategoryContext'] ) ? (bool) $attributes['ignoreCategoryContext'] : false;
			$this->article_sort_by           = !empty( $attributes['articleSortBy'] ) ? $attributes['articleSortBy'] : 'date';
			$this->article_sort_order        = !empty( $attributes['articleSortOrder'] ) ? $attributes['articleSortOrder'] : 'desc';
			$this->background_color          = isset( $attributes['backgroundColor'] ) ? $attributes['backgroundColor'] : null;
			$this->gradient                  = isset( $attributes['gradient'] ) ? $attributes['gradient'] : null;
			$this->border_color              = isset( $attributes['borderColor'] ) ? $attributes['borderColor'] : null;
			$this->style                     = ( isset( $attributes['style'] ) && is_array( $attributes['style'] ) ) ? $attributes['style'] : array();

			//columns and article count are clamped so a hand-edited block cannot
			//produce a broken grid or an unbounded query
			$this->category_columns = max( 1, min( 4, $this->category_columns ) );
			$this->num_articles     = max( 1, min( 20, $this->num_articles ) );

			//block_id must be safe as an HTML id and a CSS selector token
			$block_id = isset( $attributes['blockId'] ) ? (string) $attributes['blockId'] : '';
			$block_id = preg_replace( '/[^a-zA-Z0-9_-]/', '', $block_id );
			if( empty( $block_id ) ){
				$block_id = wp_unique_id( 'release-card-' );
			}
			$this->block_id = $block_id;

			//icon position, constrained to known flex values
			$icon_position = isset( $attributes['categoryIconPosition'] ) ? $attributes['categoryIconPosition'] : 'flex-start';
			if( !in_array( $icon_position, array( 'flex-start', 'center', 'flex-end' ), true ) ){
				$icon_position = 'flex-start';
			}
			$this->category_icon_position = $icon_position;

			/**
			* Slim saved entries { id, enabled } where array order is display order.
			* Normalized to an ordered term_id => enabled map; all display data is
			* fetched fresh at render time. An empty map means "all categories".
			*/
			$saved_category_entries = array();
			foreach( $this->categories as $saved_entry ){
				if( empty( $saved_entry ) || !is_array( $saved_entry ) ){
					continue;
				}

				$saved_term_id = 0;
				if( isset( $saved_entry['id'] ) ){
					$saved_term_id = (int) $saved_entry['id'];
				} elseif( isset( $saved_entry['term_id'] ) ){
					$saved_term_id = (int) $saved_entry['term_id'];
				}

				if( $saved_term_id <= 0 || isset( $saved_category_entries[ $saved_term_id ] ) ){
					continue;
				}

				$saved_enabled = isset( $saved_entry['enabled'] ) ? (bool) $saved_entry['enabled'] : true;

				$saved_category_entries[ $saved_term_id ] = $saved_enabled;
			}
			$this->saved_category_entries = $saved_category_entries;

			/**
			* Heading level for card titles. The headingLevel attribute feeds the
			* release_card_heading_level filter, which stays as a per-site override.
			*/
			$heading_level     = isset( $attributes['headingLevel'] ) ? (int) $attributes['headingLevel'] : 4;
			$heading_level     = (int) apply_filters( 'release_card_heading_level', $heading_level );

			/**
			* h1 is allowed so a category archive template can make the current
			* category card the page's main heading. Cards in a grid are a list
			* of links and should stay h2-h6, which the editor dropdown enforces
			* by only offering 2-6.
			*/
			$heading_level     = max( 1, min( 6, $heading_level ) );
			$this->heading_tag = 'h' . $heading_level;
		}

		/**
		* Whether this instance should adopt category-archive behaviour: leading
		* with the current category and listing its subcategories instead of the
		* full grid. False when the instance has opted out via
		* ignoreCategoryContext, so a sidebar nav keeps its full list everywhere.
		* @return (Bool) True when archive behaviour applies
		*/
		private function uses_category_context(){
			if( $this->ignore_category_context ){
				return false;
			}

			return Release_Card_Helpers::is_category_page();
		}

		/**
		* Resolve fresh category data and the per-card style strings. Memoized.
		* @return (Array) Resolved render data
		*/
		public function get_card_data(){
			if( null !== $this->card_data ){
				return $this->card_data;
			}

			/**
			* Resolve the saved arrangement to fresh category data (order
			* preserved), then append categories created after the block was last
			* saved so they appear without a resave.
			*/
			$resolved_categories = array();
			foreach( $this->saved_category_entries as $saved_term_id => $saved_enabled ){
				$resolved = Release_Card_Helpers::get_category_data( $saved_term_id, $saved_enabled );

				if( $resolved && Release_Card_Helpers::is_category_visible_to_current_user( $resolved ) ){
					$resolved_categories[] = $resolved;
				}
			}

			foreach( Release_Card_Helpers::get_all_categories() as $known_category ){
				$known_term_id = isset( $known_category['id'] ) ? (int) $known_category['id'] : 0;

				if(
					$known_term_id > 0 &&
					!isset( $this->saved_category_entries[ $known_term_id ] ) &&
					Release_Card_Helpers::is_category_visible_to_current_user( $known_category )
				){
					$resolved_categories[] = $known_category;
				}
			}

			$categories      = $resolved_categories;
			$chosen_category = null;

			//on a category archive, show the current category plus its subcategories
			if( $this->uses_category_context() ){
				$queried_term = get_queried_object();

				if( $queried_term && isset( $queried_term->term_id ) ){
					$chosen_category = Release_Card_Helpers::get_category_data( $queried_term->term_id );

					$sub_categories = Release_Card_Helpers::get_sub_categories( $queried_term );

					if( !empty( $sub_categories ) ){
						$this->sub_categories = $sub_categories;
						$categories           = $sub_categories;
					} else {
						$categories = array();
					}
				}
			}

			$style_value = '';

			/**
			* Backgrounds belong to the individual cards, not the wrapper. Preset
			* picks land in backgroundColor/gradient; CUSTOM picks land in
			* style.color.* instead. Serialization is skipped in block.json so
			* both paths are applied per card here.
			*/
			$custom_background = isset( $this->style['color']['background'] ) ? $this->style['color']['background'] : null;
			$custom_gradient   = isset( $this->style['color']['gradient'] ) ? $this->style['color']['gradient'] : null;

			if( !empty( $this->background_color ) ){
				$style_value .= Release_Card_Helpers::generate_background_style( $this->background_color, 'color' );
			} elseif( null !== $custom_background ) {
				$style_value .= Release_Card_Helpers::generate_background_style( $custom_background, 'color' );
			}

			if( !empty( $this->gradient ) ){
				$style_value .= Release_Card_Helpers::generate_background_style( $this->gradient, 'gradient' );
			} elseif( null !== $custom_gradient ) {
				$style_value .= Release_Card_Helpers::generate_background_style( $custom_gradient, 'gradient' );
			}

			/**
			* Single border path: native style.border, plus the separate
			* borderColor attribute WordPress uses for PRESET colours. A colour
			* chosen without width/style still needs to draw, so those default to
			* 1px solid.
			*/
			$border = ( isset( $this->style['border'] ) && is_array( $this->style['border'] ) ) ? $this->style['border'] : array();

			$flat_border_color = null;
			if( isset( $border['color'] ) ){
				$flat_border_color = Release_Card_Helpers::sanitize_css_color(
					Release_Card_Helpers::get_transformed_style_variable_value( $border['color'] )
				);
			} elseif( !empty( $this->border_color ) ) {
				//preset border colours arrive as a bare slug
				$flat_border_color = 'var(--wp--preset--color--' . sanitize_html_class( $this->border_color ) . ')';
			}

			if( !empty( $flat_border_color ) ){
				$border_width = isset( $border['width'] ) ? Release_Card_Helpers::sanitize_css_length( $border['width'] ) : '1px';
				$border_width = ( '' !== $border_width ) ? $border_width : '1px';
				$border_style = ( isset( $border['style'] ) && preg_match( '/^[a-z]+$/i', $border['style'] ) ) ? $border['style'] : 'solid';

				$style_value .= "border: {$border_width} {$border_style} {$flat_border_color}; ";
			} else {
				if( isset( $border['width'] ) ){
					$border_width = Release_Card_Helpers::sanitize_css_length( $border['width'] );

					if( '' !== $border_width ){
						$style_value .= 'border-width: ' . $border_width . '; ';

						//width without style would be invisible (initial border-style is none)
						if( !isset( $border['style'] ) ){
							$style_value .= 'border-style: solid; ';
						}
					}
				}

				if( isset( $border['style'] ) && preg_match( '/^[a-z]+$/i', $border['style'] ) ){
					$style_value .= 'border-style: ' . $border['style'] . '; ';
				}
			}

			//individual side borders (split mode in the border control)
			foreach( array( 'top', 'right', 'bottom', 'left' ) as $side ){
				if( isset( $border[ $side ] ) && is_array( $border[ $side ] ) ){
					$side_width = isset( $border[ $side ]['width'] ) ? Release_Card_Helpers::sanitize_css_length( $border[ $side ]['width'] ) : '1px';
					$side_width = ( '' !== $side_width ) ? $side_width : '1px';
					$side_style = ( isset( $border[ $side ]['style'] ) && preg_match( '/^[a-z]+$/i', $border[ $side ]['style'] ) ) ? $border[ $side ]['style'] : 'solid';
					$side_color = isset( $border[ $side ]['color'] ) ? Release_Card_Helpers::sanitize_css_color(
						Release_Card_Helpers::get_transformed_style_variable_value( $border[ $side ]['color'] )
					) : 'currentColor';
					$side_color = ( '' !== $side_color ) ? $side_color : 'currentColor';

					$style_value .= "border-{$side}: {$side_width} {$side_style} {$side_color}; ";
				}
			}

			//border radius: plain value, or per-corner array
			if( isset( $border['radius'] ) ){
				if( is_array( $border['radius'] ) ){
					$corners = array();
					foreach( array( 'topLeft', 'topRight', 'bottomRight', 'bottomLeft' ) as $corner ){
						$corner_value = isset( $border['radius'][ $corner ] ) ? Release_Card_Helpers::sanitize_css_length( $border['radius'][ $corner ] ) : '0';
						$corners[]    = ( '' !== $corner_value ) ? $corner_value : '0';
					}
					$style_value .= 'border-radius: ' . implode( ' ', $corners ) . '; ';
				} else {
					$radius = Release_Card_Helpers::sanitize_css_length( $border['radius'] );

					if( '' !== $radius ){
						$style_value .= 'border-radius: ' . $radius . '; ';
					}
				}
			}

			/**
			* Padding from the style attribute, or the default.
			*
			* Emitted as per-side custom properties rather than a padding
			* shorthand: an inline shorthand outranks every stylesheet selector,
			* which would make the responsive padding rules dead code. Going
			* through variables lets a media/container query redefine one side
			* while the editor's value still drives the rest.
			*/
			$padding_value = isset( $this->style['spacing']['padding'] ) ? $this->style['spacing']['padding'] : '1rem';

			$padding_sides = array();
			if( is_array( $padding_value ) ){
				foreach( array( 'top', 'right', 'bottom', 'left' ) as $side ){
					$side_padding = isset( $padding_value[ $side ] ) ? Release_Card_Helpers::sanitize_css_length( $padding_value[ $side ] ) : '1rem';
					$padding_sides[ $side ] = ( '' !== $side_padding ) ? $side_padding : '1rem';
				}
			} else {
				$padding = Release_Card_Helpers::sanitize_css_length( $padding_value );
				$padding = ( '' !== $padding ) ? $padding : '1rem';

				foreach( array( 'top', 'right', 'bottom', 'left' ) as $side ){
					$padding_sides[ $side ] = $padding;
				}
			}

			foreach( $padding_sides as $side => $side_value ){
				$style_value .= '--release-card-pad-' . $side . ': ' . $side_value . ';';
			}

			$style_value .= 'padding: var(--release-card-pad-top) var(--release-card-pad-right) var(--release-card-pad-bottom) var(--release-card-pad-left);';

			//grid gap from native style.spacing.blockGap
			$block_gap = isset( $this->style['spacing']['blockGap'] ) ? $this->style['spacing']['blockGap'] : '1.5rem';

			if( is_array( $block_gap ) ){
				//axial value: the vertical/row gap drives the grid
				$block_gap = isset( $block_gap['top'] ) ? $block_gap['top'] : '1.5rem';
			}

			$block_gap = Release_Card_Helpers::sanitize_css_length( $block_gap );
			$block_gap = ( '' !== $block_gap ) ? $block_gap : '1.5rem';

			$this->card_data = array(
				'categories'      => $categories,
				'chosen_category' => $chosen_category,
				'sub_categories'  => $this->sub_categories,
				'style_value'     => $style_value,
				'block_gap'       => $block_gap,
				'block_id'        => $this->block_id,
			);

			return $this->card_data;
		}

		/**
		* Render the full block.
		* @return (String) Block markup
		*/
		public function render(){
			$data = $this->get_card_data();

			$categories  = $data['categories'];
			$style_value = $data['style_value'];
			$block_gap   = $data['block_gap'];

			/**
			* Nothing visible: return empty output so the editor placeholder shows
			* and the frontend renders nothing rather than an empty section.
			* Category pages are excluded - they keep the current category card.
			*/
			if( !$this->uses_category_context() && !$this->has_renderable_categories( $categories ) ){
				return '';
			}

			//border and background are applied per card, not on the wrapper
			$wrapper_attributes = get_block_wrapper_attributes( array(
				'id'    => $this->block_id,
				'class' => 'release-category-card',
			) );

			$list_classes = $this->get_list_classes( count( $categories ) );

			ob_start();
			?>
			<section <?php echo $wrapper_attributes; ?>>

				<?php
				//on a category archive, lead with the current category card
				if( $this->uses_category_context() && $chosen_category = $data['chosen_category'] ):
					$current_classes = $this->get_list_classes( 1, 1 );
					?>
					<?php // role="list" is explicit: list-style:none makes VoiceOver drop implicit list semantics ?>
					<ul class="<?php echo esc_attr( $current_classes ); ?>" style="--release-card-gap: <?php echo esc_attr( $block_gap ); ?>; gap: var(--release-card-gap);" role="list">
						<li class="release-categories-list__item release-categories-list__item--current-category" style="<?php echo esc_attr( $style_value ); ?>">
							<?php $this->render_card_body( $chosen_category, true ); ?>
						</li>
					</ul>
					<?php
				endif;
				?>

				<?php
				if( !empty( $categories ) ):
					$category_releases = $this->get_batched_release_lists( $categories );
					?>
					<?php // the gap is exposed as a custom property so the stylesheet can
						// tighten it on narrow screens without !important overriding the
						// editor's chosen spacing outright ?>
					<ul class="<?php echo esc_attr( $list_classes ); ?>" style="--release-card-gap: <?php echo esc_attr( $block_gap ); ?>; gap: var(--release-card-gap);" role="list">
						<?php foreach( $categories as $category ): ?>
							<?php $this->render_card( $category, $style_value, $category_releases ); ?>
						<?php endforeach; ?>
					</ul>
					<?php
				endif;
				?>
			</section>
			<?php
			return ob_get_clean();
		}

		/**
		* Build the class list for a categories grid.
		* @param (Int) $category_count Number of categories being rendered
		* @param (Int|null) $force_columns Override the column count
		* @return (String) Space separated class list
		*/
		private function get_list_classes( $category_count, $force_columns = null ){
			$columns = ( null !== $force_columns ) ? (int) $force_columns : $this->category_columns;

			//subcategory grids on a category page use 2 columns
			if( null === $force_columns && $this->uses_category_context() ){
				$columns = 2;
			}

			$classes = array(
				'release-categories-list',
				'release-categories-list--column-' . (int) $columns,
				'release-categories-list--align-' . $this->category_align,
				'release-categories-list--type-' . $this->card_type,
			);

			if( $this->show_category_icon ){
				$classes[] = 'release-categories-list--has-icons';
			}

			//class based fallback for :has() so stretch alignment works in older browsers
			if( $this->show_article_list ){
				$classes[] = 'release-categories-list--stretch';
			}

			if( null === $force_columns && $this->uses_category_context() ){
				$classes[] = 'release-categories-list--subcategories';
			}

			return implode( ' ', $classes );
		}

		/**
		* Whether any resolved category would actually produce a card.
		* Mirrors the eligibility rules render_card() applies per entry.
		* @param (Array) $categories Resolved category arrays
		* @return (Bool) True when at least one card would render
		*/
		private function has_renderable_categories( array $categories ){
			foreach( $categories as $category ){
				if( empty( $category ) || !is_array( $category ) ){
					continue;
				}

				if( !Release_Card_Helpers::is_category_enabled( $category ) ){
					continue;
				}

				if( !isset( $category['parent'] ) || 0 !== $category['parent'] ){
					continue;
				}

				return true;
			}

			return false;
		}

		/**
		* Build the batched per-category release lists, so a grid of cards costs
		* one query rather than one per card.
		* @param (Array) $categories Resolved category arrays
		* @return (Array) term_id => WP_Post[] map
		*/
		private function get_batched_release_lists( array $categories ){
			if( !$this->show_article_list || $this->num_articles < 1 ){
				return array();
			}

			$term_ids = array();
			foreach( $categories as $eligible_category ){
				if(
					empty( $eligible_category ) ||
					!is_array( $eligible_category ) ||
					!Release_Card_Helpers::is_category_enabled( $eligible_category )
				){
					continue;
				}

				//on a category page the subcategory tiles are not top-level
				if( !$this->uses_category_context() ){
					if( !isset( $eligible_category['parent'] ) || 0 !== $eligible_category['parent'] ){
						continue;
					}
				}

				$eligible_term_id = isset( $eligible_category['term_id'] ) ? (int) $eligible_category['term_id'] : 0;

				if( $eligible_term_id > 0 ){
					$term_ids[] = $eligible_term_id;
				}
			}

			/**
			* Sorting source: the per-block controls only apply when global
			* sorting is switched off, matching the reference block. With it on,
			* the site-wide default wins so every card grid stays consistent.
			*/
			if( !$this->use_global_sorting && !empty( $this->article_sort_by ) ){
				$sort_by    = $this->article_sort_by;
				$sort_order = $this->article_sort_order;
			} else {
				$sort_by    = Release_Card_Helpers::get_global_sortby();
				$sort_order = Release_Card_Helpers::get_global_sortorder();
			}

			return Release_Card_Helpers::get_releases_for_terms(
				$term_ids,
				$this->num_articles,
				$sort_by,
				$sort_order
			);
		}

		/**
		* Render one category entry. Echoes.
		* @param (Mixed) $category Resolved category array
		* @param (String) $style_value Per-card inline style string
		* @param (Array) $category_releases Batched term_id => posts map
		*/
		public function render_card( $category, $style_value, array $category_releases ){
			if( empty( $category ) || !is_array( $category ) ){
				return;
			}

			if( !Release_Card_Helpers::is_category_enabled( $category ) ){
				return;
			}

			$is_top_level = isset( $category['parent'] ) && 0 === $category['parent'];

			//subcategory tiles on a category page are intentionally not top-level
			$is_subcategory_tile = $this->uses_category_context() && !empty( $this->sub_categories );

			if( !$is_top_level && !$is_subcategory_tile ){
				return;
			}

			$category_link = !empty( $category['custom_link'] ) ? $category['custom_link'] : ( !empty( $category['link'] ) ? $category['link'] : '' );
			if( !is_string( $category_link ) ){
				$category_link = '';
			}

			//accessible name for the card link when the visible title is hidden
			$card_aria_label = ( !$this->show_category_name && !empty( $category['name'] ) ) ? $category['name'] : '';

			$term_id = isset( $category['term_id'] ) ? (int) $category['term_id'] : 0;

			if( $this->show_article_list ):
				$cat_posts = isset( $category_releases[ $term_id ] ) ? $category_releases[ $term_id ] : array();
				?>
				<?php // card with release list - the header is the link so the list stays interactive ?>
				<li class="release-categories-list__item release-categories-list__item--has-releases" style="<?php echo esc_attr( $style_value ); ?>">
					<a class="release-categories-list__item-header" href="<?php echo esc_url( $category_link ); ?>"<?php if( $card_aria_label ): ?> aria-label="<?php echo esc_attr( $card_aria_label ); ?>"<?php endif; ?>>
						<?php $this->render_card_body( $category ); ?>
					</a>

					<?php $this->render_release_list( $cat_posts, $category_link, $category ); ?>
				</li>
			<?php else: ?>
				<?php // card without release list - the whole card is one link ?>
				<li>
					<a
						class="release-categories-list__item"
						style="<?php echo esc_attr( $style_value ); ?>"
						href="<?php echo esc_url( $category_link ); ?>"
						<?php if( $card_aria_label ): ?> aria-label="<?php echo esc_attr( $card_aria_label ); ?>"<?php endif; ?>
					>
						<?php $this->render_card_body( $category ); ?>
					</a>
				</li>
			<?php endif;
		}

		/**
		* Render the release list and View all fragment. Echoes.
		* @param (Array) $cat_posts Posts for this category
		* @param (String) $category_link The card link target
		* @param (Array) $category The resolved category
		*/
		public function render_release_list( array $cat_posts, $category_link, array $category ){
			?>
			<?php if( !empty( $cat_posts ) ): ?>
				<div class="release-list-wrapper">
					<ul class="release-list">
						<?php foreach( $cat_posts as $release_post ): ?>
							<?php
							/**
							* The release slug travels with the link.
							*
							* An article carries both a features category and a release
							* category, so its breadcrumb has to know which section the
							* reader came from. This card renders its own links rather
							* than going through a term archive, so there is no ambient
							* context for Release_Breadcrumb_Context to pick up - the
							* slug is attached here instead.
							*/
							$release_item_link = get_permalink( $release_post->ID );

							if( !empty( $category['slug'] ) ){
								$release_item_link = add_query_arg( 'release', $category['slug'], $release_item_link );
							}
							?>
							<li>
								<a href="<?php echo esc_url( $release_item_link ); ?>"><?php echo esc_html( wp_specialchars_decode( get_the_title( $release_post->ID ), ENT_QUOTES ) ); ?></a>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>

			<?php if( $this->show_view_all_link ): ?>
				<?php // the modifier pins the link to the card bottom so rows share a baseline ?>
				<div class="release-list-wrapper release-list-wrapper--view-all">
					<a class="release-category__view-all" href="<?php echo esc_url( $category_link ); ?>"><?php esc_html_e( 'View all', 'knowall-child' ); ?><span class="release-visually-hidden"><?php
						/* translators: %s: category name. Screen reader only suffix for the View all link. */
						echo esc_html( sprintf( __( ' releases in %s', 'knowall-child' ), $category['name'] ) );
					?></span></a>
				</div>
			<?php endif;
		}

		/**
		* Shared card body: icon, title, release count and description. Echoes.
		* @param (Array) $category The resolved category
		* @param (Bool) $is_current_category Whether this is the current-category card
		*/
		private function render_card_body( $category, $is_current_category = false ){
			?>
			<?php if( $this->show_category_icon && !empty( $category['thumbnail'] ) ): ?>
				<div
					class="release-categories-list__item-icon"
					style="--icon-position: <?php echo esc_attr( $this->category_icon_position ); ?>; align-items: <?php echo esc_attr( $this->category_icon_position ); ?>;"
					aria-hidden="true"
				>
					<?php
					//already sanitized in Release_Card_Helpers::get_category_thumbnail
					echo $category['thumbnail'];
					?>
				</div>
			<?php endif; ?>

			<div class="release-categories-list__item-post">
				<?php if( $this->show_category_name ): ?>
					<?php echo '<' . $this->heading_tag; ?> class="release-categories-list__item-title<?php echo $is_current_category ? ' release-categories-list__is-category-page' : ''; ?>">
						<?php echo esc_html( $category['name'] ); ?>
						<?php if( $this->show_category_posts_count && 'beside-title' === $this->posts_count_position ): ?>
							<?php echo Release_Card_Helpers::generate_release_count_markup( $category['count'] ); ?>
						<?php endif; ?>
					</<?php echo $this->heading_tag; ?>>
				<?php endif; ?>

				<div class="release-categories-list__item-post-excerpt release-categories-list__item-post-excerpt--<?php echo esc_attr( $this->posts_count_position ); ?>">

					<?php if( $this->show_category_posts_count && 'beside-title' !== $this->posts_count_position ): ?>
						<div class="release-categories-list__item-post-excerpt-count">
							<?php echo Release_Card_Helpers::generate_release_count_markup( $category['count'] ); ?>
						</div>
					<?php endif; ?>

					<?php if( $this->show_category_description && !empty( $category['description'] ) ): ?>
						<div class="release-categories-list__item-post-excerpt-entry">
							<?php echo wp_kses_post( $category['description'] ); ?>
						</div>
					<?php endif; ?>
				</div>
			</div>
			<?php
		}

	}
}
