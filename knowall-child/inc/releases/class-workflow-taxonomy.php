<?php
/**
* Registers the workflow_category taxonomy on the knowledge base article post type.
*
* This is the third section of the site, alongside Features and Releases:
*
*   ht_kb_category    -> Features           (the plugin's own taxonomy)
*   release_category  -> Releases
*   workflow_category -> Common Workflows   (this file)
*
* All three sit on the same article. One article can be a feature explanation, part
* of a release, and a step in a common workflow simultaneously - it is written once
* and appears in every section it is tagged into.
*
* Registered against the plugin's post type from the child theme, so no plugin file
* is touched and a plugin update cannot undo it.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'Workflow_Taxonomy' ) ){

	class Workflow_Taxonomy {

		//the post type these terms are attached to
		const POST_TYPE = 'ht_kb';

		//taxonomy key
		const TAXONOMY = 'workflow_category';

		//option flag for the one-shot rewrite flush
		const REWRITE_FLUSH_OPTION = 'workflow_rewrite_rules_flushed';

		//bumped whenever a rewrite-affecting arg changes
		const REWRITE_VERSION = '1';

		//how many articles a workflow archive lists before paginating
		const PER_PAGE = 5;

		//Constructor
		function __construct(){
			/**
			* Priority 11, after the knowledge base plugin has registered ht_kb on
			* the default priority of 10 - a taxonomy attached to a post type that
			* does not exist yet is silently dropped.
			*/
			add_action( 'init', array( $this, 'register_taxonomy' ), 11 );
			add_action( 'init', array( $this, 'maybe_flush_rewrite_rules' ), 12 );

			//theme switches drop the flag so rules rebuild on next load
			add_action( 'after_switch_theme', array( $this, 'schedule_rewrite_flush' ) );

			//page size for workflow archives
			add_action( 'pre_get_posts', array( $this, 'set_archive_per_page' ) );
		}

		/**
		* Register the hierarchical workflow_category taxonomy.
		*/
		function register_taxonomy(){
			$labels = array(
				'name'                       => _x( 'Workflow Categories', 'Taxonomy General Name', 'knowall-child' ),
				'singular_name'              => _x( 'Workflow Category', 'Taxonomy Singular Name', 'knowall-child' ),
				'menu_name'                  => __( 'Workflow Categories', 'knowall-child' ),
				'all_items'                  => __( 'All Workflow Categories', 'knowall-child' ),
				'parent_item'                => __( 'Parent Workflow Category', 'knowall-child' ),
				'parent_item_colon'          => __( 'Parent Workflow Category:', 'knowall-child' ),
				'new_item_name'              => __( 'New Workflow Category', 'knowall-child' ),
				'add_new_item'               => __( 'Add New Workflow Category', 'knowall-child' ),
				'edit_item'                  => __( 'Edit Workflow Category', 'knowall-child' ),
				'update_item'                => __( 'Update Workflow Category', 'knowall-child' ),
				'view_item'                  => __( 'View Workflow Category', 'knowall-child' ),
				'separate_items_with_commas' => __( 'Separate workflow categories with commas', 'knowall-child' ),
				'search_items'               => __( 'Search Workflow Categories', 'knowall-child' ),
				'add_or_remove_items'        => __( 'Add or remove workflow categories', 'knowall-child' ),
				'choose_from_most_used'      => __( 'Choose from the most used workflow categories', 'knowall-child' ),
				'not_found'                  => __( 'No workflow categories found', 'knowall-child' ),
				'back_to_items'              => __( 'Back to Workflow Categories', 'knowall-child' ),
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
				'rest_base'          => 'workflow-categories',
				'rewrite'            => array( 'slug' => 'workflow-category', 'with_front' => false, 'hierarchical' => false ),
				'capabilities'       => array(
					'manage_terms' => 'manage_categories',
					'edit_terms'   => 'manage_categories',
					'delete_terms' => 'manage_categories',
					'assign_terms' => 'edit_posts',
				),
			);

			$args = apply_filters( 'workflow_taxonomy_args', $args );

			register_taxonomy( self::TAXONOMY, self::POST_TYPE, $args );
		}

		/**
		* Set how many articles a workflow archive lists per page.
		*
		* The archive template's query block inherits the main query, which is what
		* makes /page/2/ work, so the block's own perPage is ignored and the size has
		* to be set on the main query instead. Scoped to this taxonomy only, so the
		* blog, search and every other archive keep the site-wide setting.
		*
		* @param (Object) $query The query being prepared
		* @return (Void)
		*/
		function set_archive_per_page( $query ){
			if( is_admin() || !$query->is_main_query() ){
				return;
			}

			if( !$query->is_tax( self::TAXONOMY ) ){
				return;
			}

			$per_page = (int) apply_filters( 'workflow_category_per_page', self::PER_PAGE );

			if( $per_page > 0 ){
				$query->set( 'posts_per_page', $per_page );
			}
		}

		/**
		* Flush rewrite rules once after the taxonomy is registered.
		*
		* Version stamped so a future rewrite change triggers one more flush without
		* a manual permalink save, and host keyed so a database copied between
		* environments still flushes on the new host - see the same pattern in
		* functions.php for the SSO routes.
		*/
		function maybe_flush_rewrite_rules(){
			$stamp = self::REWRITE_VERSION . ':' . strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

			if( get_option( self::REWRITE_FLUSH_OPTION ) === $stamp ){
				return;
			}

			flush_rewrite_rules();
			update_option( self::REWRITE_FLUSH_OPTION, $stamp );
		}

		/**
		* Drop the flush flag so rules rebuild on the next load.
		*/
		function schedule_rewrite_flush(){
			delete_option( self::REWRITE_FLUSH_OPTION );
		}

	} //end class
} //end class exists
