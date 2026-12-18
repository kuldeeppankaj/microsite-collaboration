<?php
/**
* Enforces the Category Access level set on release_category terms.
*
* Three layers:
*  - single release: redirect if any assigned category restricts the visitor
*  - category archive: redirect if that category restricts the visitor
*  - loops/feeds: exclude releases in restricted categories from queries
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'Release_Access' ) ){
	class Release_Access {

		//releases live on the knowledge base article post type
		const POST_TYPE = 'ht_kb';
		const TAXONOMY  = 'release_category';

		/**
		* Every taxonomy whose terms carry an access level.
		*
		* One instance guards them all rather than one instance per taxonomy: the
		* query filter adds a tax_query clause, and running it twice would AND the
		* two together, hiding anything that was not in both vocabularies.
		*
		* @return (Array) Taxonomy names
		*/
		public static function taxonomies(){
			$taxonomies = array( self::TAXONOMY );

			if( class_exists( 'Workflow_Taxonomy' ) ){
				$taxonomies[] = Workflow_Taxonomy::TAXONOMY;
			}

			//only those actually registered, so an early call cannot warn
			$taxonomies = array_filter( $taxonomies, 'taxonomy_exists' );

			return array_values( array_unique( apply_filters( 'release_access_taxonomies', $taxonomies ) ) );
		}

		/**
		* Every section term on a post, across all guarded taxonomies.
		*
		* Returned flat rather than grouped by taxonomy: the caller only needs to
		* know whether any one of them denies access, and which vocabulary that
		* term came from makes no difference to the answer.
		*
		* @param (Int) $post_id The post
		* @return (Array) Term objects
		*/
		public static function get_section_terms( $post_id ){
			$terms = array();

			foreach( self::taxonomies() as $taxonomy ){
				$found = get_the_terms( $post_id, $taxonomy );

				if( !is_wp_error( $found ) && !empty( $found ) ){
					$terms = array_merge( $terms, $found );
				}
			}

			return $terms;
		}

		//Constructor
		function __construct(){
			add_action( 'template_redirect', array( $this, 'guard_restricted_views' ) );
			add_action( 'pre_get_posts', array( $this, 'exclude_restricted_from_queries' ) );
		}

		/**
		* Whether the current user satisfies a given access level.
		* @param (String) $level The access level key
		* @return (Bool) True when the current user may view
		*/
		function user_can_access( $level ){
			switch( $level ){
				case 'admin':
					return current_user_can( 'manage_options' ) || ( class_exists( 'SSO_Roles' ) && SSO_Roles::current_user_is_training_admin() );

				case 'logged_in':
					return is_user_logged_in();

				case 'public':
				default:
					return true;
			}
		}

		/**
		* Get the restricted category term IDs the current user cannot view.
		* @return (Array) Term IDs
		*/
		function get_restricted_term_ids(){
			$terms = get_terms( array(
				'taxonomy'   => self::taxonomies(),
				'hide_empty' => false,
				'fields'     => 'ids',
			) );

			if( is_wp_error( $terms ) || empty( $terms ) ){
				return array();
			}

			$restricted = array();
			foreach( $terms as $term_id ){
				$level = releases_get_category_access( $term_id );
				if( !$this->user_can_access( $level ) ){
					$restricted[] = (int) $term_id;
				}
			}

			return $restricted;
		}

		/**
		* Redirect unauthorized visitors away from restricted singles and archives.
		*/
		function guard_restricted_views(){
			//editors and above with edit access are never locked out of their own content
			if( current_user_can( 'edit_others_posts' ) ){
				return;
			}

			$blocked = false;

			//single release - blocked when ANY assigned category restricts the visitor
			if( is_singular( self::POST_TYPE ) ){
				$terms = self::get_section_terms( get_queried_object_id() );

				if( !is_wp_error( $terms ) && !empty( $terms ) ){
					foreach( $terms as $term ){
						if( !$this->user_can_access( releases_get_category_access( $term->term_id ) ) ){
							$blocked = true;
							break;
						}
					}
				}
			}

			//category archive - blocked when that category restricts the visitor
			if( is_tax( self::taxonomies() ) ){
				$term = get_queried_object();

				if( $term && isset( $term->term_id ) && !$this->user_can_access( releases_get_category_access( $term->term_id ) ) ){
					$blocked = true;
				}
			}

			if( !$blocked ){
				return;
			}

			//logged out visitors get a chance to log in and come back; logged in
			//visitors who still lack access go home, since logging in again
			//would not help them
			if( !is_user_logged_in() ){
				wp_safe_redirect( wp_login_url( get_permalink() ) );
				exit;
			}

			wp_safe_redirect( home_url( '/' ) );
			exit;
		}

		/**
		* Exclude releases in restricted categories from front end queries,
		* so restricted items do not leak through archives, feeds or search.
		* @param (Object) $query The WP_Query instance
		*/
		function exclude_restricted_from_queries( $query ){
			if( is_admin() || !$query->is_main_query() ){
				return;
			}

			if( current_user_can( 'edit_others_posts' ) ){
				return;
			}

			//only touch queries that can return releases
			$post_type = $query->get( 'post_type' );
			$touches_releases = ( self::POST_TYPE === $post_type )
				|| ( is_array( $post_type ) && in_array( self::POST_TYPE, $post_type, true ) )
				|| $query->is_post_type_archive( self::POST_TYPE )
				|| $query->is_tax( self::taxonomies() )
				|| $query->is_search()
				|| $query->is_feed();

			if( !$touches_releases ){
				return;
			}

			$restricted = $this->get_restricted_term_ids();

			if( empty( $restricted ) ){
				return;
			}

			$tax_query = $query->get( 'tax_query' );
			$tax_query = ( !empty( $tax_query ) && is_array( $tax_query ) ) ? $tax_query : array();

			$tax_query[] = array(
				'taxonomy' => self::taxonomies(),
				'field'    => 'term_id',
				'terms'    => $restricted,
				'operator' => 'NOT IN',
			);

			$query->set( 'tax_query', $tax_query );
		}

	} //end class
} //end class exists
