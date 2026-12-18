<?php
/**
* Site_Search_Rest
*
* Serves live search results to the block.
*
* Authentication is required. The microsite's content is for signed in staff, so
* an unauthenticated request is refused outright rather than returning an empty
* result set - an endpoint that answers "no results" to a stranger still confirms
* the endpoint exists and leaks nothing useful, but refusing is clearer and
* cheaper.
*
* Note this is a cookie authenticated route, so the browser's REST nonce is what
* identifies the user. Without it WordPress treats the request as logged out.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'Site_Search_Rest' ) ){

	class Site_Search_Rest {

		const NAMESPACE_V1 = 'knowall-child/v1';

		//Constructor
		function __construct(){
			add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		}

		/**
		* Register the search route.
		*/
		function register_routes(){
			register_rest_route( self::NAMESPACE_V1, '/search', array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'search' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'q' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => function( $value ){
							//strip tags rather than sanitize_text_field, so a term
							//containing an ampersand or quote still searches
							return trim( wp_strip_all_tags( (string) $value ) );
						},
					),
					'post_type' => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
					'per_group' => array(
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			) );
		}

		/**
		* Only signed in users may search.
		*
		* @return (Bool|WP_Error) True when permitted
		*/
		function check_permission(){
			if( !is_user_logged_in() ){
				return new WP_Error(
					'site_search_auth_required',
					__( 'You must be signed in to search.', 'knowall-child' ),
					array( 'status' => 401 )
				);
			}

			return true;
		}

		/**
		* Run the search and shape the response.
		*
		* @param (Object) $request The REST request
		* @return (Object) REST response
		*/
		function search( $request ){
			require_once dirname( __FILE__ ) . '/class-site-search-engine.php';

			$term = (string) $request->get_param( 'q' );

			$results = Site_Search_Engine::search( $term, array(
				'post_type' => (string) $request->get_param( 'post_type' ),
				'per_group' => $request->get_param( 'per_group' ) ? absint( $request->get_param( 'per_group' ) ) : Site_Search_Engine::PER_GROUP,
			) );

			/**
			* The full results URL is built server side, so the script does not
			* have to know the site's permalink structure.
			*/
			$results['results_url'] = Site_Search_Engine::get_results_url(
				$term,
				(string) $request->get_param( 'post_type' )
			);

			$response = rest_ensure_response( $results );

			/**
			* Results depend on who is asking - a Manager and an Agent get
			* different rows - so a shared cache must not serve one user's
			* results to another.
			*/
			$response->header( 'Cache-Control', 'private, no-store, max-age=0' );

			return $response;
		}

	}
}
