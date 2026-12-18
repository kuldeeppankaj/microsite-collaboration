<?php
/**
* Registers the release_category taxonomy on the knowledge base article post type.
*
* There is deliberately no release post type any more.
*
* The original design had releases as their own post type, which meant an article
* that was both a feature explanation and part of a release had to be written
* twice - once as an article, once as a release - and the two copies then drifted
* apart. One article now carries both taxonomies instead: ht_kb_category places it
* in the features section, release_category places it in a release. Written once,
* shown in both.
*
* release_category is attached to the plugin's own post type from here, which
* needs no change to the plugin itself - the taxonomy is simply registered against
* ht_kb, so a plugin update cannot undo it.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'Releases_CPT' ) ){
	class Releases_CPT {

		/**
		* The post type releases now live on - the knowledge base article.
		*
		* Kept as a constant rather than the literal so the blocks and templates
		* that reference it keep working, and so a future change of post type is one
		* edit rather than many.
		*/
		const POST_TYPE = 'ht_kb';

		//hierarchical (category) taxonomy key
		const CATEGORY_TAXONOMY = 'release_category';

		/**
		* Tags use the knowledge base's own taxonomy.
		*
		* A separate release_tag was a second vocabulary for the same job, so an
		* article tagged "login" as an article and "login" as a release ended up with
		* two unrelated terms. ht_kb_tag is now the single tag vocabulary.
		*/
		const TAG_TAXONOMY = 'ht_kb_tag';

		//option flag used to flush rewrite rules once, rather than on every load
		const REWRITE_FLUSH_OPTION = 'releases_rewrite_rules_flushed';

		//bumped whenever a rewrite-affecting arg changes, to trigger a single re-flush
		const REWRITE_VERSION = '2';

		//how many releases a category page lists before paginating
		const PER_PAGE = 5;

		//Constructor
		function __construct(){
			/**
			* Priority 11 so this runs after the knowledge base plugin has registered
			* ht_kb on the default priority of 10 - a taxonomy attached to a post type
			* that does not exist yet is silently dropped.
			*/
			add_action( 'init', array( $this, 'register_taxonomies' ), 11 );

			//one-shot rewrite flush - runs after registration on the same request
			add_action( 'init', array( $this, 'maybe_flush_rewrite_rules' ), 11 );

			//theme switches drop the flag so rules rebuild on next load
			add_action( 'after_switch_theme', array( $this, 'schedule_rewrite_flush' ) );

			//page size for release category archives - see set_category_per_page()
			add_action( 'pre_get_posts', array( $this, 'set_category_per_page' ) );
		}

		/**
		* Set how many releases a category archive lists per page.
		*
		* The template's query block is set to inherit the main query, which is what
		* makes the URL's /page/2/ work and keeps the archive behaving like every
		* other archive on the site. The consequence is that the block's own perPage
		* is ignored - an inheriting query takes its size from the main query, which
		* is the site-wide Settings > Reading value.
		*
		* Changing that setting would repaginate the blog, the search results and
		* every other archive too, so the size is set here instead: scoped to the
		* main query for a release category, and nothing else.
		*
		* @param (Object) $query The query being prepared
		* @return (Void)
		*/
		function set_category_per_page( $query ){
			//admin list tables and secondary queries are left alone
			if( is_admin() || !$query->is_main_query() ){
				return;
			}

			if( !$query->is_tax( self::CATEGORY_TAXONOMY ) ){
				return;
			}

			/**
			* Filterable so the number can be changed without editing the theme, and
			* so a future settings field can feed it.
			*/
			$per_page = (int) apply_filters( 'release_category_per_page', self::PER_PAGE );

			if( $per_page > 0 ){
				$query->set( 'posts_per_page', $per_page );
			}
		}

		/**
		* Register the release category taxonomy.
		*/
		function register_taxonomies(){
			$this->register_category_taxonomy();
		}

		/**
		* Register the hierarchical release_category taxonomy
		*/
		function register_category_taxonomy(){
			$labels = array(
				'name'                       => _x( 'Release Categories', 'Taxonomy General Name', 'knowall-child' ),
				'singular_name'              => _x( 'Release Category', 'Taxonomy Singular Name', 'knowall-child' ),
				/**
				* Spelled out rather than just "Categories": the taxonomy now sits
				* under the knowledge base menu alongside the plugin's own
				* categories, so an unqualified label would be ambiguous.
				*/
				'menu_name'                  => __( 'Release Categories', 'knowall-child' ),
				'all_items'                  => __( 'All Release Categories', 'knowall-child' ),
				'parent_item'                => __( 'Parent Release Category', 'knowall-child' ),
				'parent_item_colon'          => __( 'Parent Release Category:', 'knowall-child' ),
				'new_item_name'              => __( 'New Release Category', 'knowall-child' ),
				'add_new_item'               => __( 'Add New Release Category', 'knowall-child' ),
				'edit_item'                  => __( 'Edit Release Category', 'knowall-child' ),
				'update_item'                => __( 'Update Release Category', 'knowall-child' ),
				'view_item'                  => __( 'View Release Category', 'knowall-child' ),
				'separate_items_with_commas' => __( 'Separate release categories with commas', 'knowall-child' ),
				'search_items'               => __( 'Search Release Categories', 'knowall-child' ),
				'add_or_remove_items'        => __( 'Add or remove release categories', 'knowall-child' ),
				'choose_from_most_used'      => __( 'Choose from the most used release categories', 'knowall-child' ),
				'not_found'                  => __( 'No release categories found', 'knowall-child' ),
				'back_to_items'              => __( 'Back to Release Categories', 'knowall-child' ),
			);

			$args = array(
				'labels'             => $labels,
				'hierarchical'       => true,
				'public'             => true,
				'show_ui'            => true,
				'show_admin_column'  => true,
				'show_in_nav_menus'  => true,
				'show_tagcloud'      => false,
				'show_in_rest'       => true,
				'rest_base'          => 'release-categories',
				'rewrite'            => array( 'slug' => 'release-category', 'with_front' => false, 'hierarchical' => false ),
				'capabilities'       => array(
					'manage_terms' => 'manage_categories',
					'edit_terms'   => 'manage_categories',
					'delete_terms' => 'manage_categories',
					'assign_terms' => 'edit_posts',
				),
			);

			$args = apply_filters( 'releases_category_taxonomy_args', $args );

			register_taxonomy( self::CATEGORY_TAXONOMY, self::POST_TYPE, $args );
		}

		/**
		* Flush rewrite rules once after the taxonomy is registered.
		* Guarded by a version-stamped option - flush_rewrite_rules() on every
		* request is expensive and rebuilds the whole rule set.
		*/
		function maybe_flush_rewrite_rules(){
			if( self::REWRITE_VERSION === get_option( self::REWRITE_FLUSH_OPTION ) ){
				return;
			}

			flush_rewrite_rules();
			update_option( self::REWRITE_FLUSH_OPTION, self::REWRITE_VERSION );
		}

		/**
		* Drop the flush flag so rules rebuild on the next load
		*/
		function schedule_rewrite_flush(){
			delete_option( self::REWRITE_FLUSH_OPTION );
		}

	} //end class
} //end class exists
