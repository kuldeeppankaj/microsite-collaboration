<?php
/**
* Release_Breadcrumbs_Trail
*
* Builds the breadcrumb trail for releases and release categories.
*
* Structure mirrors the Heroic KB breadcrumb: an array of paths, each path an
* ordered list of crumbs. A release assigned to several categories produces one
* path per category, so every route to the article is shown.
*
*   Home > Features > Parent Category > Sub Category > Current Release
*   |      |          |                                |
*   |      |          ancestor terms (deepest last)     current item
*   |      the archive crumb - a chosen page, or the releases archive
*   the site home
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'Release_Breadcrumbs_Trail' ) ){

	class Release_Breadcrumbs_Trail {

		/**
		* Section content lives on knowledge base articles.
		*
		* This was 'release' when releases were their own post type. That post type has
		* since been removed - an article now carries a release_category term instead -
		* so the old value made is_singular() never match and the block rendered
		* nothing at all on article pages.
		*/
		const POST_TYPE = 'ht_kb';
		//the default section taxonomy, for blocks saved before taxonomy was an option
		const TAXONOMY  = 'release_category';

		/**
		* The section taxonomy this trail describes.
		*
		* Held per instance rather than as a constant, so one block serves every
		* section - Releases, Common Workflows and any added later. Fixing it to
		* release_category meant the block rendered nothing at all when placed in a
		* Common Workflows header, because it looked for release terms on a page that
		* has none.
		*
		* @var (String)
		*/
		private $taxonomy = self::TAXONOMY;

		//normalized options
		private $show_home_link;
		private $home_text;
		private $show_archive_link;
		private $archive_text;
		private $archive_page_id;
		private $show_current_item;

		/**
		* @param (Array) $options Normalized block attributes
		*/
		public function __construct( array $options = array() ){
			$this->show_home_link    = isset( $options['show_home_link'] ) ? (bool) $options['show_home_link'] : true;
			$this->home_text         = isset( $options['home_text'] ) ? (string) $options['home_text'] : '';
			$this->show_archive_link = isset( $options['show_archive_link'] ) ? (bool) $options['show_archive_link'] : true;
			$this->archive_text      = isset( $options['archive_text'] ) ? (string) $options['archive_text'] : '';
			$this->archive_page_id   = isset( $options['archive_page_id'] ) ? absint( $options['archive_page_id'] ) : 0;
			$this->show_current_item = isset( $options['show_current_item'] ) ? (bool) $options['show_current_item'] : true;

			//only a registered taxonomy, so a stale attribute cannot warn
			if( !empty( $options['taxonomy'] ) && taxonomy_exists( $options['taxonomy'] ) ){
				$this->taxonomy = (string) $options['taxonomy'];
			}
		}

		/**
		* Build every breadcrumb path for the current request.
		* @return (Array) List of paths, each a list of crumb arrays
		*/
		public function get_paths(){
			if( is_tax( $this->taxonomy ) ){
				return $this->get_category_paths();
			}

			if( is_singular( self::POST_TYPE ) ){
				return $this->get_single_paths();
			}

			if( is_post_type_archive( self::POST_TYPE ) ){
				return $this->get_archive_paths();
			}

			return array();
		}

		/**
		* The leading crumbs shared by every path: Home, then the archive crumb.
		* @return (Array) Crumb list
		*/
		private function get_lead_crumbs(){
			$crumbs = array();

			if( $this->show_home_link ){
				$home_text = ( '' !== trim( $this->home_text ) ) ? $this->home_text : __( 'Home', 'knowall-child' );

				$crumbs[] = array(
					'label' => $home_text,
					'url'   => home_url( '/' ),
					'type'  => 'home',
				);
			}

			if( $this->show_archive_link ){
				$archive_crumb = $this->get_archive_crumb();

				if( $archive_crumb ){
					$crumbs[] = $archive_crumb;
				}
			}

			return $crumbs;
		}

		/**
		* The archive crumb: a chosen page when one is set, otherwise the
		* releases post type archive. Skipped entirely when neither resolves,
		* rather than emitting a crumb with no destination.
		* @return (Array|null) Crumb array, or null when unavailable
		*/
		private function get_archive_crumb(){
			//an explicitly chosen page wins
			if( $this->archive_page_id > 0 ){
				$page = get_post( $this->archive_page_id );

				if( $page && 'publish' === $page->post_status ){
					$label = ( '' !== trim( $this->archive_text ) ) ? $this->archive_text : get_the_title( $page );

					return array(
						'label' => $label,
						'url'   => get_permalink( $page ),
						'type'  => 'archive_page',
					);
				}
			}

			//fall back to the post type archive
			$archive_url = get_post_type_archive_link( self::POST_TYPE );

			if( empty( $archive_url ) ){
				return null;
			}

			$label = ( '' !== trim( $this->archive_text ) ) ? $this->archive_text : $this->get_archive_label();

			return array(
				'label' => $label,
				'url'   => $archive_url,
				'type'  => 'archive',
			);
		}

		/**
		* The default archive label, taken from the post type's own labels so it
		* follows any relabelling of the CPT.
		* @return (String) Label
		*/
		private function get_archive_label(){
			$post_type = get_post_type_object( self::POST_TYPE );

			if( $post_type && !empty( $post_type->labels->name ) ){
				return $post_type->labels->name;
			}

			return __( 'Releases', 'knowall-child' );
		}

		/**
		* Crumbs for a term's ancestors, outermost first, excluding the term.
		* @param (Object) $term The term whose ancestors are wanted
		* @return (Array) Crumb list
		*/
		private function get_term_ancestor_crumbs( $term ){
			$crumbs = array();

			if( !$term || is_wp_error( $term ) || empty( $term->parent ) ){
				return $crumbs;
			}

			$ancestors = get_ancestors( $term->term_id, $this->taxonomy, 'taxonomy' );

			//get_ancestors returns nearest parent first - reverse for trail order
			$ancestors = array_reverse( $ancestors );

			foreach( $ancestors as $ancestor_id ){
				$ancestor = get_term( $ancestor_id, $this->taxonomy );

				if( !$ancestor || is_wp_error( $ancestor ) ){
					continue;
				}

				//a restricted category is not a usable destination
				if( !$this->is_term_visible( $ancestor ) ){
					continue;
				}

				$crumbs[] = $this->get_term_crumb( $ancestor );
			}

			return $crumbs;
		}

		/**
		* Build a crumb for a single term, honouring any Custom Link override.
		* @param (Object) $term The term
		* @return (Array) Crumb array
		*/
		private function get_term_crumb( $term ){
			$url = get_term_link( $term, $this->taxonomy );

			if( is_wp_error( $url ) ){
				$url = '';
			}

			//the Custom Link term meta overrides the archive URL
			if( function_exists( 'releases_get_category_custom_link' ) ){
				$custom_link = releases_get_category_custom_link( $term->term_id );

				if( !empty( $custom_link ) ){
					$url = $custom_link;
				}
			}

			return array(
				'label' => $term->name,
				'url'   => $url,
				'type'  => 'category',
			);
		}

		/**
		* Whether a category is viewable by the current user, honouring the
		* Category Access term meta so restricted categories are not exposed.
		* @param (Object) $term The term
		* @return (Bool) True when visible
		*/
		private function is_term_visible( $term ){
			if( !function_exists( 'releases_get_category_access' ) ){
				return true;
			}

			if( current_user_can( 'edit_others_posts' ) ){
				return true;
			}

			$level = releases_get_category_access( $term->term_id );

			switch( $level ){
				case 'admin':
					return current_user_can( 'manage_options' ) || ( class_exists( 'SSO_Roles' ) && SSO_Roles::current_user_is_training_admin() );

				case 'logged_in':
					return is_user_logged_in();
			}

			return true;
		}

		/**
		* Trail for a release category archive.
		* @return (Array) One path
		*/
		private function get_category_paths(){
			$term = get_queried_object();

			if( !$term || !isset( $term->term_id ) ){
				return array();
			}

			$crumbs = $this->get_lead_crumbs();

			$crumbs = array_merge( $crumbs, $this->get_term_ancestor_crumbs( $term ) );

			//the queried term itself is the current item
			if( $this->show_current_item ){
				$crumbs[] = array(
					'label' => $term->name,
					'url'   => '',
					'type'  => 'current',
				);
			}

			return array( $crumbs );
		}

		/**
		* Trail for a single release.
		*
		* A release can sit in several categories, but the breadcrumb shows ONE
		* route - stacking a trail per category is unreadable once an item is
		* filed in more than two places. The chosen category is the deepest one
		* (most ancestors), so the trail is the most specific path to the item;
		* ties break on name so the choice is stable between requests rather
		* than following term_id order.
		*
		* @return (Array) A single path, wrapped in an array
		*/
		private function get_single_paths(){
			$post_id = get_queried_object_id();

			$terms = wp_get_post_terms( $post_id, $this->taxonomy );

			if( is_wp_error( $terms ) ){
				$terms = array();
			}

			//only categories the visitor may actually reach
			$terms = array_filter( $terms, array( $this, 'is_term_visible' ) );

			$current_crumb = array(
				'label' => get_the_title( $post_id ),
				'url'   => get_permalink( $post_id ),
				'type'  => 'current',
			);

			$crumbs = $this->get_lead_crumbs();

			$term = $this->pick_primary_term( $terms, $post_id );

			if( $term ){
				$crumbs = array_merge( $crumbs, $this->get_term_ancestor_crumbs( $term ) );

				//the category the release sits in
				$crumbs[] = $this->get_term_crumb( $term );
			}

			if( $this->show_current_item ){
				$crumbs[] = $current_crumb;
			}

			return array( $crumbs );
		}

		/**
		* Choose which category represents a release in the breadcrumb.
		*
		* A release can sit in many categories, so the trail has to pick one:
		*
		*   1. the category the visitor navigated from, when they arrived from a
		*      release category archive - so clicking an item under "Formal
		*      Structure Concept" keeps that category in the trail rather than
		*      jumping to an unrelated one
		*   2. otherwise the deepest category, so a direct hit or a search engine
		*      visit still gets the most specific route
		*
		* Ties break on name so the fallback is stable between requests rather
		* than following term_id order.
		*
		* Filterable, so a site can defer to a real primary-category plugin:
		* add_filter( 'release_breadcrumbs_primary_term', function( $term, $terms, $post_id ){ ... }, 10, 3 );
		*
		* @param (Array) $terms Visible terms assigned to the release
		* @param (Int) $post_id The release ID
		* @return (Object|null) The chosen term, or null when there are none
		*/
		private function pick_primary_term( $terms, $post_id ){
			$terms = array_values( (array) $terms );

			if( empty( $terms ) ){
				return apply_filters( 'release_breadcrumbs_primary_term', null, $terms, $post_id );
			}

			//the category the visitor came from wins, when it is one of this
			//release's own categories
			$referred = $this->get_referring_term( $terms );

			if( $referred ){
				return apply_filters( 'release_breadcrumbs_primary_term', $referred, $terms, $post_id );
			}

			$best  = null;
			$depth = -1;

			foreach( $terms as $term ){
				$term_depth = count( get_ancestors( $term->term_id, $this->taxonomy, 'taxonomy' ) );

				if( $term_depth > $depth ){
					$best  = $term;
					$depth = $term_depth;
					continue;
				}

				//same depth - keep the alphabetically first so the pick is stable
				if( $term_depth === $depth && $best && strcasecmp( $term->name, $best->name ) < 0 ){
					$best = $term;
				}
			}

			return apply_filters( 'release_breadcrumbs_primary_term', $best, $terms, $post_id );
		}

		/**
		* Resolve the referring URL to one of the release's own categories.
		*
		* Only same-site referrers are considered, and the resolved term must be
		* assigned to this release - so an arbitrary referrer cannot inject a
		* category the item does not belong to.
		*
		* @param (Array) $terms The release's visible terms
		* @return (Object|null) The referring term, or null
		*/
		private function get_referring_term( $terms ){
			if( empty( $_SERVER['HTTP_REFERER'] ) ){
				return null;
			}

			$referer = wp_unslash( (string) $_SERVER['HTTP_REFERER'] );

			//same host only - ignore anything arriving from elsewhere
			$referer_host = wp_parse_url( $referer, PHP_URL_HOST );
			$home_host    = wp_parse_url( home_url(), PHP_URL_HOST );

			if( empty( $referer_host ) || strtolower( $referer_host ) !== strtolower( (string) $home_host ) ){
				return null;
			}

			$path = (string) wp_parse_url( $referer, PHP_URL_PATH );

			if( '' === $path ){
				return null;
			}

			/**
			* Match the taxonomy's rewrite base, then take the last path segment
			* as the term slug. Hierarchical rewrites put ancestors in the path,
			* and the deepest segment is the category actually being viewed.
			*/
			$taxonomy = get_taxonomy( $this->taxonomy );
			$base     = ( $taxonomy && !empty( $taxonomy->rewrite['slug'] ) ) ? $taxonomy->rewrite['slug'] : $this->taxonomy;

			if( false === strpos( $path, '/' . $base . '/' ) ){
				return null;
			}

			$segments = array_values( array_filter( explode( '/', $path ) ) );
			$slug     = end( $segments );

			if( empty( $slug ) ){
				return null;
			}

			//only accept a slug that is genuinely one of this release's categories
			foreach( $terms as $term ){
				if( $term->slug === $slug ){
					return $term;
				}
			}

			return null;
		}

		/**
		* Trail for the releases post type archive - Home, then the archive as
		* the current item. The archive crumb itself is suppressed so the same
		* destination does not appear twice.
		* @return (Array) One path
		*/
		private function get_archive_paths(){
			$crumbs = array();

			if( $this->show_home_link ){
				$home_text = ( '' !== trim( $this->home_text ) ) ? $this->home_text : __( 'Home', 'knowall-child' );

				$crumbs[] = array(
					'label' => $home_text,
					'url'   => home_url( '/' ),
					'type'  => 'home',
				);
			}

			/**
			* When a page is chosen it is a different destination from the
			* archive, so it still belongs in the trail.
			*/
			if( $this->show_archive_link && $this->archive_page_id > 0 ){
				$page_crumb = $this->get_archive_crumb();

				if( $page_crumb && 'archive_page' === $page_crumb['type'] ){
					$crumbs[] = $page_crumb;
				}
			}

			if( $this->show_current_item ){
				$crumbs[] = array(
					'label' => ( '' !== trim( $this->archive_text ) ) ? $this->archive_text : $this->get_archive_label(),
					'url'   => get_post_type_archive_link( self::POST_TYPE ),
					'type'  => 'current',
				);
			}

			return array( $crumbs );
		}

	}
}
